<?php

namespace Tests\Feature;

use App\Jobs\SchedulePostJob;
use App\Mail\PostPublishStatusMail;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\YouTubePublishService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A used-up YouTube quota postpones that target (post_targets.deferred_until)
 * instead of failing it, and postar:publish-scheduled picks it up once.
 */
class YouTubeQuotaDeferralTest extends TestCase
{
    use RefreshDatabase;

    private const INIT = 'https://www.googleapis.com/upload/youtube/v3/videos?*';

    private const TIKTOK = 'https://open.tiktokapis.com/v2/post/publish';

    private User $user;

    private Post $post;

    private PostTarget $youtube;

    protected function setUp(): void
    {
        parent::setUp();

        // 02:00 in Los Angeles (PST, UTC-8).
        Carbon::setTestNow('2026-12-24 10:00:00');
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('public');
        Storage::fake('r2');

        $this->user = User::factory()->create()->fresh();
        // A path per test: on Windows a faked upload keeps its file handle open.
        $path = 'media/'.Str::uuid().'.mp4';
        Storage::disk('public')->put($path, 'video');
        $this->post = Post::factory()->create([
            'user_id' => $this->user->id,
            'status' => 'scheduled',
            'scheduled_at' => now()->subMinute(),
            'video_path' => $path,
            'thumbnail_path' => null,
        ]);
        $this->post->media()->create(['type' => 'video', 'path' => $path, 'position' => 0]);
        $this->youtube = $this->target('youtube', Crypt::encrypt('yt-token'));
    }

    private function target(string $platform, string $token, ?array $options = null): PostTarget
    {
        $account = SocialAccount::factory()->create([
            'user_id' => $this->user->id,
            'platform' => $platform,
            'platform_user_id' => "{$platform}-1",
            'access_token' => $token,
            'token_expires_at' => now()->addYear(),
        ]);

        return $this->post->targets()->create(['social_account_id' => $account->id, 'status' => 'pending', 'platform_options' => $options]);
    }

    private function youtubeError(string $reason, int $status = 403, string $message = 'raw'): PromiseInterface
    {
        return Http::response(['error' => [
            'code' => $status,
            'message' => $message,
            'errors' => [['domain' => 'youtube.quota', 'reason' => $reason, 'message' => $message]],
        ]], $status);
    }

    private function runScheduler(): void
    {
        $this->artisan('postar:publish-scheduled')->assertSuccessful();
    }

    // ── When it is tried again ──────────────────────────────────────────────

    #[DataProvider('resetTimes')]
    public function test_next_quota_reset_follows_los_angeles_midnight(string $now, string $expected): void
    {
        Carbon::setTestNow($now);

        $this->assertSame($expected, YouTubePublishService::nextQuotaReset()->format('Y-m-d H:i:s'));
    }

    /** UTC now → UTC reset (+5 minutes) */
    public static function resetTimes(): array
    {
        return [
            'winter (PST)' => ['2026-12-24 10:00:00', '2026-12-25 08:05:00'],
            'summer (PDT)' => ['2026-07-01 10:00:00', '2026-07-02 07:05:00'],
            'same UTC day, before LA midnight' => ['2026-07-01 06:59:00', '2026-07-01 07:05:00'],
            'day the clocks go forward' => ['2026-03-08 09:00:00', '2026-03-09 07:05:00'],
            'day the clocks go back' => ['2026-11-01 08:00:00', '2026-11-02 08:05:00'],
        ];
    }

    #[DataProvider('dailyLimits')]
    public function test_daily_limits_defer_the_target(array $error, string $reason, string $until): void
    {
        Http::fake([self::INIT => $this->youtubeError(...$error)]);

        SchedulePostJob::dispatchSync($this->youtube->id);

        $this->youtube->refresh();
        $this->assertSame('pending', $this->youtube->status);
        $this->assertSame($reason, $this->youtube->deferred_reason);
        $this->assertSame($until, $this->youtube->deferred_until->format('Y-m-d H:i:s'));
        $this->assertNull($this->youtube->error_message);
        $this->assertNotSame('failed', $this->post->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public static function dailyLimits(): array
    {
        return [
            'project quota' => [['quotaExceeded'], 'youtube_project_quota', '2026-12-25 08:05:00'],
            'daily bucket reported as a rate limit' => [
                ['rateLimitExceeded', 429, "Quota exceeded for quota metric 'Video Uploads' and limit 'Video Uploads per day'"],
                'youtube_project_quota', '2026-12-25 08:05:00',
            ],
            'channel limit' => [['uploadLimitExceeded', 400], 'youtube_channel_upload_limit', '2026-12-25 10:00:00'],
        ];
    }

    #[DataProvider('ordinaryErrors')]
    public function test_other_errors_still_fail_and_retry(array $error): void
    {
        Http::fake([self::INIT => $this->youtubeError(...$error)]);

        try {
            SchedulePostJob::dispatchSync($this->youtube->id);
            $this->fail('Expected the job to rethrow for a retry.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Failed to initialize', $e->getMessage());
        }

        $this->assertSame('failed', $this->youtube->refresh()->status);
        $this->assertNull($this->youtube->deferred_until);
    }

    public static function ordinaryErrors(): array
    {
        return [
            'forbidden' => [['forbidden']],
            'per-minute rate limit' => [['rateLimitExceeded', 429, "limit 'Video Uploads per minute'"]],
        ];
    }

    // ── Pickup ──────────────────────────────────────────────────────────────

    public function test_deferred_target_is_picked_up_exactly_once(): void
    {
        Http::fake([self::INIT => $this->youtubeError('quotaExceeded')]);
        SchedulePostJob::dispatchSync($this->youtube->id);
        $this->assertSame('publishing', $this->post->fresh()->status);

        Queue::fake();

        // Not before the reset, from the scheduler or a leftover duplicate job.
        Carbon::setTestNow('2026-12-25 08:04:00');
        $this->runScheduler();
        Queue::assertNothingPushed();
        (new SchedulePostJob($this->youtube->id))->handle();
        $this->assertNotNull($this->youtube->fresh()->deferred_until);

        // After it: once, however many times the scheduler runs before the job does.
        Carbon::setTestNow('2026-12-25 08:05:00');
        $this->runScheduler();
        $this->runScheduler();
        Queue::assertPushed(SchedulePostJob::class, 1);
    }

    public function test_deferred_target_is_published_after_the_reset(): void
    {
        Http::fake([
            self::INIT => Http::sequence()
                ->pushResponse($this->youtubeError('quotaExceeded'))
                ->push('', 200, ['Location' => 'https://upload.youtube.test/1']),
            'https://upload.youtube.test/*' => Http::response(['id' => 'yt-video-1']),
        ]);

        $this->runScheduler(); // sync queue: runs the job
        $this->assertSame('pending', $this->youtube->refresh()->status);

        Carbon::setTestNow('2026-12-25 08:05:00');
        $this->runScheduler();

        $this->youtube->refresh();
        $this->assertSame('published', $this->youtube->status);
        $this->assertSame('yt-video-1', $this->youtube->platform_post_id);
        $this->assertNull($this->youtube->deferred_until);
        $this->assertNull($this->youtube->deferred_reason);
        $this->assertSame('published', $this->post->fresh()->status);
        Mail::assertQueued(PostPublishStatusMail::class, 1);
    }

    public function test_a_failed_dispatch_gives_the_target_back(): void
    {
        $until = now()->subMinute()->toImmutable();
        $this->youtube->update(['deferred_until' => $until, 'deferred_reason' => 'youtube_project_quota']);
        $this->post->update(['status' => 'publishing']);

        config(['queue.default' => 'missing']);
        $this->runScheduler();

        $this->youtube->refresh();
        $this->assertSame('pending', $this->youtube->status);
        $this->assertTrue($until->startOfSecond()->equalTo($this->youtube->deferred_until));
        $this->assertSame('youtube_project_quota', $this->youtube->deferred_reason);
    }

    public function test_a_post_moved_to_the_future_waits_for_its_new_time(): void
    {
        $this->youtube->update(['deferred_until' => now()->subMinute(), 'deferred_reason' => 'youtube_project_quota']);
        $this->post->update(['status' => 'publishing', 'scheduled_at' => now()->addDays(3)]);
        Queue::fake();

        $this->runScheduler();
        Queue::assertNothingPushed();

        Carbon::setTestNow(now()->addDays(3));
        $this->runScheduler();
        Queue::assertPushed(SchedulePostJob::class, 1);
    }

    // ── Together with TikTok ────────────────────────────────────────────────

    public function test_deferring_youtube_does_not_affect_the_tiktok_target(): void
    {
        $tiktok = $this->target('tiktok', 'tt-token', ['privacy_level' => 'SELF_ONLY']);
        Http::fake([
            self::INIT => Http::sequence()
                ->pushResponse($this->youtubeError('quotaExceeded'))
                ->push('', 200, ['Location' => 'https://upload.youtube.test/1']),
            'https://upload.youtube.test/*' => Http::response(['id' => 'yt-video-1']),
            self::TIKTOK.'/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
            self::TIKTOK.'/video/init/' => Http::response(['data' => ['publish_id' => 'p1', 'upload_url' => 'https://upload.tiktok.test/1'], 'error' => ['code' => 'ok']]),
            'https://upload.tiktok.test/*' => Http::response('', 201),
            self::TIKTOK.'/status/fetch/' => Http::response(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => ['9']], 'error' => ['code' => 'ok']]),
        ]);

        $this->runScheduler();

        $this->assertSame('pending', $this->youtube->refresh()->status);
        $this->assertSame('published', $tiktok->refresh()->status);
        $this->assertSame('publishing', $this->post->fresh()->status);
        Mail::assertNothingOutgoing();

        Carbon::setTestNow('2026-12-25 08:05:00');
        $this->runScheduler();

        $this->assertSame('published', $this->youtube->refresh()->status);
        $this->assertSame('published', $this->post->fresh()->status);
        Http::assertSentCount(7); // 4 to TikTok (posted once), 3 to YouTube (init, init, upload)
    }

    public function test_api_exposes_the_reason_and_new_time(): void
    {
        Http::fake([self::INIT => $this->youtubeError('quotaExceeded')]);
        SchedulePostJob::dispatchSync($this->youtube->id);

        $this->actingAs($this->user)->getJson('/api/posts')
            ->assertOk()
            ->assertJsonPath('data.0.targets.0.status', 'pending')
            ->assertJsonPath('data.0.targets.0.deferred_reason', 'youtube_project_quota')
            ->assertJsonPath('data.0.targets.0.deferred_until', '2026-12-25T08:05:00.000000Z');
    }

    public function test_scheduling_the_post_again_clears_the_deferral(): void
    {
        $this->youtube->update(['deferred_until' => now()->addDay(), 'deferred_reason' => 'youtube_project_quota']);
        Queue::fake();

        $this->actingAs($this->user)->postJson('/api/posts', [
            'video_id' => $this->post->id,
            'social_account_ids' => [$this->youtube->social_account_id],
        ])->assertCreated();

        $this->assertNull($this->youtube->refresh()->deferred_until);
        $this->assertNull($this->youtube->deferred_reason);
    }

    public function test_deferral_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_24_000001_add_deferral_to_post_targets_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('post_targets', 'deferred_until'));
        $this->assertFalse(Schema::hasColumn('post_targets', 'deferred_reason'));

        $migration->up();
        $this->assertTrue(Schema::hasColumns('post_targets', ['deferred_until', 'deferred_reason']));
    }
}
