<?php

namespace Tests\Feature;

use App\Jobs\SchedulePostJob;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Platforms\TikTokPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TikTok Content Posting API (Direct Post): what we send, the rules we enforce
 * when a post is saved, and the creator_info check right before publishing.
 */
class TikTokDirectPostTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://open.tiktokapis.com/v2/post/publish';

    private const VIDEO_BYTES = '0123456789abcdefghijklmno';

    private User $user;

    private SocialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('public');
        Storage::fake('r2');
        config(['app.url' => 'https://api.postar.test']);
        URL::forceRootUrl('https://api.postar.test');
        URL::forceScheme('https');

        $this->user = User::factory()->create()->fresh();
        DB::table('plans')->where('id', $this->user->plan_id)->update(['max_social_accounts' => 5]);
        $this->account = $this->tiktokAccount('tt-1');
    }

    private function tiktokAccount(string $externalId): SocialAccount
    {
        return SocialAccount::factory()->create([
            'user_id' => $this->user->id,
            'platform' => 'tiktok',
            'platform_user_id' => $externalId,
            'access_token' => 'tt-token',
            'token_expires_at' => now()->addDay(),
        ]);
    }

    private function makePost(string $type = 'video', string $disk = 'public', array $media = []): Post
    {
        $path = "media/{$this->user->id}/file.".($type === 'video' ? 'mp4' : 'jpg');
        Storage::disk($disk)->put($path, self::VIDEO_BYTES);

        $post = Post::factory()->create([
            'user_id' => $this->user->id,
            'status' => 'scheduled',
            'scheduled_at' => now()->subMinute(),
            'caption' => 'Hello',
            'duration' => 0,
            'video_path' => $type === 'video' ? $path : null,
            'thumbnail_path' => null,
        ]);
        $post->media()->create(['type' => $type, 'path' => $path, 'position' => 0] + $media);

        return $post;
    }

    private function target(Post $post, ?array $options): PostTarget
    {
        return $post->targets()->create([
            'social_account_id' => $this->account->id,
            'status' => 'pending',
            'platform_options' => $options,
        ]);
    }

    private function fakeTikTok(array $creator = [], array $extra = []): void
    {
        Http::fake($extra + [
            self::API.'/creator_info/query/' => Http::response([
                'data' => $creator + [
                    'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'],
                    'comment_disabled' => false,
                    'duet_disabled' => false,
                    'stitch_disabled' => false,
                    'max_video_post_duration_sec' => 600,
                ],
                'error' => ['code' => 'ok'],
            ]),
            self::API.'/video/init/' => Http::response([
                'data' => ['publish_id' => 'pub_1', 'upload_url' => 'https://upload.tiktok.test/video?id=1'],
                'error' => ['code' => 'ok'],
            ]),
            self::API.'/content/init/' => Http::response([
                'data' => ['publish_id' => 'pub_1'],
                'error' => ['code' => 'ok'],
            ]),
            'https://upload.tiktok.test/*' => Http::response('', 201),
            self::API.'/status/fetch/' => Http::response([
                'data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => ['777']],
                'error' => ['code' => 'ok'],
            ]),
        ]);
    }

    private function publish(PostTarget $target): PostTarget
    {
        SchedulePostJob::dispatchSync($target->id);

        return $target->refresh();
    }

    /** The JSON body sent to TikTok's init endpoint. */
    private function sentInit(string $endpoint): array
    {
        $sent = Http::recorded(fn (Request $r) => $r->url() === self::API.$endpoint);
        $this->assertCount(1, $sent);

        return $sent->first()[0]->data();
    }

    private function assertNothingPosted(): void
    {
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/init/') || str_contains($r->url(), 'upload.'));
    }

    // ── Commercial disclosure and interactions ──────────────────────────────

    #[DataProvider('disclosures')]
    public function test_photo_posts_send_the_disclosure(array $options, bool $organic, bool $branded): void
    {
        $this->fakeTikTok();
        $target = $this->publish($this->target($this->makePost('image'), ['privacy_level' => 'PUBLIC_TO_EVERYONE'] + $options));

        $this->assertSame('published', $target->status);
        $info = $this->sentInit('/content/init/')['post_info'];
        $this->assertSame($organic, $info['brand_organic_toggle']);
        $this->assertSame($branded, $info['brand_content_toggle']);
        $this->assertArrayNotHasKey('disable_duet', $info);
        $this->assertArrayNotHasKey('disable_stitch', $info);
    }

    #[DataProvider('disclosures')]
    public function test_videos_always_send_both_disclosure_booleans(array $options, bool $organic, bool $branded): void
    {
        $this->fakeTikTok();
        $this->publish($this->target($this->makePost(), ['privacy_level' => 'PUBLIC_TO_EVERYONE'] + $options));

        $info = $this->sentInit('/video/init/')['post_info'];
        $this->assertSame($organic, $info['brand_organic_toggle']);
        $this->assertSame($branded, $info['brand_content_toggle']);
    }

    public static function disclosures(): array
    {
        return [
            'none' => [[], false, false],
            'your brand' => [['commercial_content_toggle' => true, 'brand_organic_toggle' => '1'], true, false],
            'branded content' => [['commercial_content_toggle' => true, 'brand_content_toggle' => 1], false, true],
            'both' => [['commercial_content_toggle' => true, 'brand_organic_toggle' => true, 'brand_content_toggle' => true], true, true],
        ];
    }

    public function test_interactions_not_explicitly_allowed_are_disabled(): void
    {
        $this->fakeTikTok();
        $this->publish($this->target($this->makePost(), [
            'privacy_level' => 'PUBLIC_TO_EVERYONE',
            'disable_comment' => false,
            'disable_duet' => null,
        ]));

        $info = $this->sentInit('/video/init/')['post_info'];
        $this->assertFalse($info['disable_comment']);
        $this->assertTrue($info['disable_duet']);
        $this->assertTrue($info['disable_stitch']);
    }

    public function test_interactions_the_creator_turned_off_are_force_disabled(): void
    {
        $this->fakeTikTok(['comment_disabled' => true, 'stitch_disabled' => true]);
        $target = $this->publish($this->target($this->makePost(), [
            'privacy_level' => 'PUBLIC_TO_EVERYONE',
            'disable_comment' => false,
            'disable_duet' => false,
            'disable_stitch' => false,
        ]));

        $this->assertSame('published', $target->status);
        $info = $this->sentInit('/video/init/')['post_info'];
        $this->assertTrue($info['disable_comment']);
        $this->assertFalse($info['disable_duet']);
        $this->assertTrue($info['disable_stitch']);
    }

    // ── FILE_UPLOAD ─────────────────────────────────────────────────────────

    #[DataProvider('disks')]
    public function test_file_upload_is_the_default_and_sends_the_whole_file(string $disk): void
    {
        $this->fakeTikTok();
        $target = $this->publish($this->target($this->makePost(disk: $disk), ['privacy_level' => 'SELF_ONLY']));

        $this->assertSame('published', $target->status);
        $this->assertSame('777', $target->platform_post_id);
        $this->assertSame([
            'source' => 'FILE_UPLOAD',
            'video_size' => 25,
            'chunk_size' => 25,
            'total_chunk_count' => 1,
        ], $this->sentInit('/video/init/')['source_info']);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r->hasHeader('Content-Range', 'bytes 0-24/25')
            && $r->body() === self::VIDEO_BYTES);
    }

    public static function disks(): array
    {
        return ['public' => ['public'], 'r2' => ['r2']];
    }

    public function test_upload_sends_exactly_the_declared_ranges(): void
    {
        Http::fake(['https://upload.tiktok.test/*' => Http::sequence()->push('', 206)->push('', 201)]);
        Storage::disk('public')->put('clip.mp4', self::VIDEO_BYTES);

        $upload = new \ReflectionMethod(TikTokPublishService::class, 'uploadVideoFile');
        $upload->invoke(app(TikTokPublishService::class), 'https://upload.tiktok.test/v', Storage::disk('public')->path('clip.mp4'), 25, [[0, 9], [10, 24]], 'target');

        $sent = Http::recorded()->map(fn ($pair) => [$pair[0]->header('Content-Range')[0], $pair[0]->body()])->all();
        $this->assertSame([
            ['bytes 0-9/25', '0123456789'],
            ['bytes 10-24/25', 'abcdefghijklmno'],
        ], $sent);
    }

    // ── PULL_FROM_URL and the signed media link ─────────────────────────────

    #[DataProvider('disks')]
    public function test_pull_from_url_gives_tiktok_a_working_link(string $disk): void
    {
        config(['services.tiktok.video_upload_method' => 'PULL_FROM_URL']);
        $this->fakeTikTok();
        $target = $this->publish($this->target($this->makePost(disk: $disk), ['privacy_level' => 'SELF_ONLY']));

        $this->assertSame('published', $target->status);
        $source = $this->sentInit('/video/init/')['source_info'];
        $this->assertSame(['source', 'video_url'], array_keys($source));
        $this->assertStringStartsWith('https://api.postar.test/api/media/', $source['video_url']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');

        // Still valid after TikTok's 1-hour download window.
        $this->travel(2)->hours();
        $response = $this->get($source['video_url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Length', '25');
        $this->assertSame(self::VIDEO_BYTES, $response->streamedContent());

        $this->travel(5)->hours();
        $this->get($source['video_url'])->assertForbidden();
    }

    public function test_media_link_rejects_a_changed_signature_and_a_missing_file(): void
    {
        $media = $this->makePost()->media()->sole();
        $url = URL::temporarySignedRoute('media.raw', now()->addHour(), ['media' => $media->id]);

        $this->get($url.'x')->assertForbidden();

        Storage::disk('public')->delete($media->path);
        $this->get($url)->assertNotFound();
    }

    public function test_pull_from_url_needs_a_public_https_host(): void
    {
        config(['services.tiktok.video_upload_method' => 'PULL_FROM_URL']);
        URL::forceRootUrl('http://localhost');
        URL::forceScheme('http');
        $this->fakeTikTok();
        $target = $this->target($this->makePost(), ['privacy_level' => 'SELF_ONLY']);

        try {
            $this->publish($target);
        } catch (\RuntimeException) {
            // rethrown for the queue to retry
        }

        $this->assertSame('failed', $target->refresh()->status);
        $this->assertStringContainsString('APP_URL', $target->error_message);
        $this->assertNothingPosted();
    }

    // ── Publish-time checks ─────────────────────────────────────────────────

    #[DataProvider('invalidStoredOptions')]
    public function test_invalid_stored_options_fail_instead_of_falling_back(?array $options, string $message): void
    {
        $this->fakeTikTok();
        $target = $this->publish($this->target($this->makePost(), $options));

        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString($message, $target->error_message);
        Http::assertNothingSent();
    }

    public static function invalidStoredOptions(): array
    {
        return [
            'no options' => [null, 'Select who can view this post'],
            'no privacy level' => [['disable_comment' => false], 'Select who can view this post'],
            'private branded content' => [['privacy_level' => 'SELF_ONLY', 'brand_content_toggle' => true], 'Branded content visibility cannot be set to private.'],
            'incomplete disclosure' => [['privacy_level' => 'SELF_ONLY', 'commercial_content_toggle' => true], 'You need to indicate if your content promotes yourself, a third party, or both.'],
        ];
    }

    #[DataProvider('cannotPostCodes')]
    public function test_publishing_stops_when_the_creator_cannot_post(string $code): void
    {
        $this->fakeTikTok(extra: [self::API.'/creator_info/query/' => Http::response(['data' => [], 'error' => ['code' => $code, 'message' => 'raw']])]);
        $target = $this->publish($this->target($this->makePost(), ['privacy_level' => 'SELF_ONLY']));

        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('Please try again later', $target->error_message);
        $this->assertNothingPosted();
    }

    public static function cannotPostCodes(): array
    {
        return [['spam_risk_too_many_posts'], ['spam_risk_user_banned_from_posting'], ['reached_active_user_cap']];
    }

    public function test_publishing_stops_when_the_privacy_level_is_no_longer_offered(): void
    {
        $this->fakeTikTok(['privacy_level_options' => ['FOLLOWER_OF_CREATOR', 'SELF_ONLY']]);
        $target = $this->publish($this->target($this->makePost(), ['privacy_level' => 'PUBLIC_TO_EVERYONE']));

        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('no longer available', $target->error_message);
        $this->assertNothingPosted();
    }

    public function test_publishing_stops_when_the_video_is_too_long(): void
    {
        $this->fakeTikTok(['max_video_post_duration_sec' => 60]);
        $target = $this->publish($this->target($this->makePost(media: ['duration' => 61]), ['privacy_level' => 'SELF_ONLY']));

        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('up to 60 seconds', $target->error_message);
        $this->assertNothingPosted();
    }

    public function test_a_video_of_exactly_the_maximum_duration_is_published(): void
    {
        $this->fakeTikTok(['max_video_post_duration_sec' => 60]);
        $target = $this->publish($this->target($this->makePost(media: ['duration' => 60]), ['privacy_level' => 'SELF_ONLY']));

        $this->assertSame('published', $target->status);
    }

    public function test_a_general_creator_info_failure_is_retried(): void
    {
        $this->fakeTikTok(extra: [self::API.'/creator_info/query/' => Http::response(['error' => ['code' => 'internal_error', 'message' => 'oops']], 500)]);
        $target = $this->target($this->makePost(), ['privacy_level' => 'SELF_ONLY']);

        // Rethrown, so the queue retries it (a permanent failure is not rethrown).
        try {
            $this->publish($target);
            $this->fail('Expected the job to rethrow.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('oops', $e->getMessage());
        }
        $this->assertNothingPosted();
    }

    public function test_target_is_processing_while_tiktok_works_on_it(): void
    {
        $target = $this->target($this->makePost(), ['privacy_level' => 'SELF_ONLY']);
        $seen = [];
        $this->fakeTikTok(extra: [
            'https://upload.tiktok.test/*' => function () use ($target, &$seen) {
                $seen[] = $target->fresh()->status;

                return Http::response('', 201);
            },
            self::API.'/status/fetch/' => function () use ($target, &$seen) {
                $seen[] = $target->fresh()->status;

                return Http::response(['data' => ['status' => 'PUBLISH_COMPLETE'], 'error' => ['code' => 'ok']]);
            },
        ]);

        $this->publish($target);

        $this->assertSame(['uploading', 'processing'], $seen);
        $this->assertSame('published', $target->status);
    }

    // ── creator-info endpoint ───────────────────────────────────────────────

    public function test_creator_info_tells_cannot_post_now_from_a_failure(): void
    {
        Http::fake([self::API.'/creator_info/query/' => Http::sequence()
            ->push(['data' => [], 'error' => ['code' => 'spam_risk_too_many_posts', 'message' => 'raw']])
            ->push(['error' => ['code' => 'internal_error', 'message' => 'raw']], 500)]);

        $this->actingAs($this->user)->getJson('/api/tiktok/creator-info')
            ->assertStatus(409)
            ->assertJsonPath('code', 'tiktok_cannot_post_now')
            ->assertJsonPath('tiktok_code', 'spam_risk_too_many_posts');

        $this->actingAs($this->user)->getJson('/api/tiktok/creator-info')
            ->assertStatus(500)
            ->assertJsonPath('code', 'tiktok_creator_info_failed');
    }

    // ── Rules on create and update ──────────────────────────────────────────

    /** shared tiktok_options, this account's overrides, invalid field (null = valid) */
    public static function optionSets(): array
    {
        return [
            'privacy missing' => [['disable_comment' => false], [], 'privacy_level'],
            'nothing sent' => [[], [], 'privacy_level'],
            'privacy emptied by the override' => [['privacy_level' => 'SELF_ONLY'], ['privacy_level' => null], 'privacy_level'],
            'disclosure on, no brand' => [['commercial_content_toggle' => true], ['privacy_level' => 'PUBLIC_TO_EVERYONE'], 'commercial_content_toggle'],
            'brand cleared by the override' => [
                ['commercial_content_toggle' => true, 'brand_organic_toggle' => true],
                ['privacy_level' => 'PUBLIC_TO_EVERYONE', 'brand_organic_toggle' => false],
                'commercial_content_toggle',
            ],
            'branded and private' => [
                ['commercial_content_toggle' => true, 'brand_content_toggle' => true],
                ['privacy_level' => 'SELF_ONLY'],
                'privacy_level',
            ],
            'valid: your brand, private' => [['commercial_content_toggle' => true, 'brand_organic_toggle' => true], ['privacy_level' => 'SELF_ONLY'], null],
            'valid: branded, friends' => [['commercial_content_toggle' => true, 'brand_content_toggle' => true], ['privacy_level' => 'MUTUAL_FOLLOW_FRIENDS'], null],
            'valid: no disclosure' => [['privacy_level' => 'SELF_ONLY'], [], null],
        ];
    }

    #[DataProvider('optionSets')]
    public function test_rules_on_create(array $shared, array $override, ?string $invalid): void
    {
        Queue::fake();
        $post = $this->makePost();
        $post->update(['status' => 'draft', 'scheduled_at' => null]);

        $response = $this->actingAs($this->user)->postJson('/api/posts', [
            'video_id' => $post->id,
            'publish_at' => now()->addDay()->toIso8601String(),
        ] + $this->targetFields($shared, $override));

        if ($invalid === null) {
            $response->assertCreated();

            return;
        }

        $response->assertStatus(422)->assertJsonValidationErrors("account_options.{$this->account->id}.{$invalid}");
        $this->assertSame('draft', $post->fresh()->status);
        $this->assertSame(0, $post->targets()->count());
        Queue::assertNothingPushed();
    }

    #[DataProvider('optionSets')]
    public function test_rules_on_update(array $shared, array $override, ?string $invalid): void
    {
        $post = $this->makePost();
        $post->update(['scheduled_at' => now()->addDay()]);
        $target = $this->target($post, null);

        $response = $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", ['title' => 'Changed'] + $this->targetFields($shared, $override));

        if ($invalid === null) {
            $response->assertOk();
            $this->assertNotNull($target->fresh()->platform_options);

            return;
        }

        $response->assertStatus(422)->assertJsonValidationErrors("account_options.{$this->account->id}.{$invalid}");
        $this->assertNotSame('Changed', $post->fresh()->title);
        $this->assertNull($target->fresh()->platform_options);
    }

    private function targetFields(array $shared, array $override): array
    {
        return array_filter([
            'social_account_ids' => [$this->account->id],
            'tiktok_options' => $shared,
            'account_options' => $override ? [$this->account->id => $override] : [],
        ]);
    }

    public function test_each_account_is_validated_on_its_own(): void
    {
        Queue::fake();
        $second = $this->tiktokAccount('tt-2');
        $post = $this->makePost();

        $this->actingAs($this->user)->postJson('/api/posts', [
            'video_id' => $post->id,
            'social_account_ids' => [$this->account->id, $second->id],
            'account_options' => [$this->account->id => ['privacy_level' => 'SELF_ONLY']],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors("account_options.{$second->id}.privacy_level")
            ->assertJsonMissingValidationErrors("account_options.{$this->account->id}.privacy_level");
    }

    public function test_updates_that_do_not_touch_targets_still_work(): void
    {
        $post = $this->makePost();
        $this->target($post, null); // saved before the rules existed

        $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", ['title' => 'New', 'publish_at' => now()->addDays(2)->toIso8601String()])
            ->assertOk();
        $this->assertSame('New', $post->fresh()->title);
    }

    public function test_update_keeps_stored_options_and_ignores_finished_targets(): void
    {
        $post = $this->makePost();
        $pending = $this->target($post, ['privacy_level' => 'SELF_ONLY']);
        $done = $this->tiktokAccount('tt-2');
        $post->targets()->create(['social_account_id' => $done->id, 'status' => 'published']);

        $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", ['social_account_ids' => [$this->account->id, $done->id]])
            ->assertOk();

        $this->assertSame(['privacy_level' => 'SELF_ONLY'], $pending->fresh()->platform_options);
    }
}
