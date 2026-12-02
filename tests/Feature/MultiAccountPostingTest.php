<?php

namespace Tests\Feature;

use App\Jobs\SchedulePostJob;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 2 of docs/MULTI_ACCOUNT_PLAN.md: posting to specific accounts
 * (social_account_ids + account_options), legacy platforms[] compatibility,
 * target sync on update, per-account creator info, account labels/defaults.
 */
class MultiAccountPostingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('r2');

        $this->user = User::factory()->create()->fresh();
        DB::table('plans')->where('id', $this->user->plan_id)->update(['max_social_accounts' => 5]);
    }

    private function account(string $platform, string $externalId, array $extra = [], ?User $owner = null): SocialAccount
    {
        return SocialAccount::factory()->create(array_merge([
            'user_id' => ($owner ?? $this->user)->id,
            'platform' => $platform,
            'platform_user_id' => $externalId,
            'is_active' => true,
            'token_expires_at' => now()->addDay(),
        ], $extra));
    }

    private function videoPost(): Post
    {
        $post = Post::factory()->create(['user_id' => $this->user->id, 'status' => 'draft']);
        $path = "media/{$this->user->id}/clip.mp4";
        Storage::disk('public')->put($path, 'fake-video');
        $post->media()->create(['type' => 'video', 'path' => $path, 'position' => 0]);

        return $post;
    }

    private function schedule(array $payload)
    {
        return $this->actingAs($this->user)->postJson('/api/posts', $payload + [
            'publish_at' => now()->addDay()->toIso8601String(),
        ]);
    }

    // ── store ───────────────────────────────────────────────────────────────

    public function test_post_to_two_tiktok_accounts_with_different_options(): void
    {
        $brand = $this->account('tiktok', 'tt-brand');
        $personal = $this->account('tiktok', 'tt-personal');
        $youtube = $this->account('youtube', 'yt-1');
        $post = $this->videoPost();

        $this->schedule([
            'video_id' => $post->id,
            'social_account_ids' => [$brand->id, $personal->id, $youtube->id],
            'tiktok_options' => ['privacy_level' => 'PUBLIC_TO_EVERYONE', 'disable_comment' => false],
            'account_options' => [
                $personal->id => ['privacy_level' => 'SELF_ONLY', 'brand_content_toggle' => true],
            ],
            'youtube_options' => ['privacy' => 'unlisted'],
        ])->assertCreated();

        $targets = $post->targets()->get()->keyBy('social_account_id');
        $this->assertCount(3, $targets);

        $this->assertSame(['privacy_level' => 'PUBLIC_TO_EVERYONE', 'disable_comment' => false], $targets[$brand->id]->platform_options);
        $this->assertSame([
            'privacy_level' => 'SELF_ONLY',
            'disable_comment' => false,
            'brand_content_toggle' => true,
        ], $targets[$personal->id]->platform_options);
        $this->assertSame(['privacy' => 'unlisted'], $targets[$youtube->id]->platform_options);

        Queue::assertPushed(SchedulePostJob::class, 3);
    }

    public function test_another_users_account_id_is_rejected(): void
    {
        $other = User::factory()->create();
        $foreign = $this->account('tiktok', 'tt-foreign', [], $other);
        $post = $this->videoPost();

        $this->schedule(['video_id' => $post->id, 'social_account_ids' => [$foreign->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('social_account_ids.0');

        $this->assertSame(0, $post->targets()->count());
    }

    public function test_unlinked_or_inactive_account_is_rejected(): void
    {
        $unlinked = $this->account('tiktok', 'tt-gone');
        $unlinked->delete();
        $inactive = $this->account('youtube', 'yt-off', ['is_active' => false]);
        $post = $this->videoPost();

        $this->schedule(['video_id' => $post->id, 'social_account_ids' => [$unlinked->id, $inactive->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['social_account_ids.0', 'social_account_ids.1']);
    }

    public function test_account_options_for_unselected_account_are_rejected(): void
    {
        $a = $this->account('tiktok', 'tt-a');
        $b = $this->account('tiktok', 'tt-b');
        $post = $this->videoPost();

        $this->schedule([
            'video_id' => $post->id,
            'social_account_ids' => [$a->id],
            'account_options' => [$b->id => ['privacy_level' => 'SELF_ONLY']],
        ])->assertStatus(422)->assertJsonValidationErrors("account_options.{$b->id}");
    }

    public function test_account_options_are_validated_against_the_accounts_platform(): void
    {
        $tiktok = $this->account('tiktok', 'tt-a');
        $post = $this->videoPost();

        $this->schedule([
            'video_id' => $post->id,
            'social_account_ids' => [$tiktok->id],
            'account_options' => [$tiktok->id => ['privacy_level' => 'EVERYONE_PLEASE']],
        ])->assertStatus(422)->assertJsonValidationErrors("account_options.{$tiktok->id}.privacy_level");
    }

    public function test_legacy_platforms_with_one_account_still_works(): void
    {
        $tiktok = $this->account('tiktok', 'tt-only');
        $post = $this->videoPost();

        $this->schedule([
            'video_id' => $post->id,
            'platforms' => ['tiktok'],
            'tiktok_options' => ['privacy_level' => 'SELF_ONLY'],
        ])->assertCreated();

        $target = $post->targets()->sole();
        $this->assertSame($tiktok->id, $target->social_account_id);
        $this->assertSame(['privacy_level' => 'SELF_ONLY'], $target->platform_options);
    }

    public function test_legacy_platforms_with_several_accounts_is_ambiguous(): void
    {
        $this->account('tiktok', 'tt-a');
        $this->account('tiktok', 'tt-b');
        $post = $this->videoPost();

        $this->schedule(['video_id' => $post->id, 'platforms' => ['tiktok']])
            ->assertStatus(422)
            ->assertJson(['error' => 'ambiguous_platform', 'platforms' => ['tiktok']]);
    }

    public function test_legacy_platforms_without_account_keeps_missing_response(): void
    {
        $post = $this->videoPost();

        $this->schedule(['video_id' => $post->id, 'platforms' => ['youtube']])
            ->assertStatus(422)
            ->assertJson(['missing' => ['youtube']]);
    }

    public function test_targets_are_required(): void
    {
        $post = $this->videoPost();

        $this->schedule(['video_id' => $post->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['social_account_ids', 'platforms']);
    }

    // ── update ──────────────────────────────────────────────────────────────

    public function test_update_syncs_pending_targets_and_keeps_published_ones(): void
    {
        $keep = $this->account('tiktok', 'tt-keep');
        $drop = $this->account('tiktok', 'tt-drop');
        $published = $this->account('youtube', 'yt-done');
        $add = $this->account('instagram', 'ig-new');
        $post = $this->videoPost();
        $post->update(['status' => 'scheduled', 'scheduled_at' => now()->addDay()]);

        $post->targets()->create(['social_account_id' => $keep->id, 'status' => 'pending', 'platform_options' => ['privacy_level' => 'PUBLIC_TO_EVERYONE']]);
        $post->targets()->create(['social_account_id' => $drop->id, 'status' => 'pending']);
        $post->targets()->create(['social_account_id' => $published->id, 'status' => 'published', 'platform_post_id' => 'yt-123']);

        $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", [
            'social_account_ids' => [$keep->id, $published->id, $add->id],
            'account_options' => [$keep->id => ['privacy_level' => 'SELF_ONLY']],
            'youtube_options' => ['privacy' => 'private'],
        ])->assertOk();

        $targets = $post->targets()->get()->keyBy('social_account_id');

        $this->assertEqualsCanonicalizing([$keep->id, $published->id, $add->id], $targets->keys()->all());
        $this->assertSame(['privacy_level' => 'SELF_ONLY'], $targets[$keep->id]->platform_options);
        $this->assertSame('published', $targets[$published->id]->status, 'published target must not be reset');
        $this->assertNull($targets[$published->id]->platform_options);
        $this->assertSame('pending', $targets[$add->id]->status);
    }

    public function test_update_without_targets_leaves_them_alone(): void
    {
        $a = $this->account('tiktok', 'tt-a');
        $post = $this->videoPost();
        $post->targets()->create(['social_account_id' => $a->id, 'status' => 'pending', 'platform_options' => ['privacy_level' => 'SELF_ONLY']]);

        $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", ['title' => 'New title'])->assertOk();

        $this->assertSame(['privacy_level' => 'SELF_ONLY'], $post->targets()->sole()->platform_options);
    }

    public function test_update_with_legacy_platform_stores_options_as_array(): void
    {
        $tiktok = $this->account('tiktok', 'tt-a');
        $post = $this->videoPost();
        $post->targets()->create(['social_account_id' => $tiktok->id, 'status' => 'pending']);

        $this->actingAs($this->user)->putJson("/api/posts/{$post->id}", [
            'platform' => 'tiktok',
            'tiktok_options' => ['privacy_level' => 'MUTUAL_FOLLOW_FRIENDS'],
        ])->assertOk();

        // Previously json_encode()d on top of the array cast (double-encoded string).
        $this->assertSame(['privacy_level' => 'MUTUAL_FOLLOW_FRIENDS'], $post->targets()->sole()->platform_options);
    }

    // ── index filter ────────────────────────────────────────────────────────

    public function test_posts_can_be_filtered_by_account(): void
    {
        $a = $this->account('tiktok', 'tt-a');
        $b = $this->account('tiktok', 'tt-b');
        $postA = $this->videoPost();
        $postB = $this->videoPost();
        $postA->targets()->create(['social_account_id' => $a->id, 'status' => 'pending']);
        $postB->targets()->create(['social_account_id' => $b->id, 'status' => 'pending']);

        $ids = $this->actingAs($this->user)->getJson("/api/posts?social_account_id={$b->id}")
            ->assertOk()->json('data.*.id');

        $this->assertSame([$postB->id], $ids);
    }

    // ── calendar + dashboard (phase 5) ──────────────────────────────────────

    public function test_calendar_events_name_the_account(): void
    {
        $brand = $this->account('tiktok', 'tt-brand', ['label' => 'Brand', 'account_name' => 'Real']);
        $plain = $this->account('tiktok', 'tt-plain', ['account_name' => null, 'username' => 'plainuser']);
        $post = $this->videoPost();
        $post->update(['status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
        $post->targets()->create(['social_account_id' => $brand->id, 'status' => 'pending']);
        $post->targets()->create(['social_account_id' => $plain->id, 'status' => 'pending']);

        $events = collect($this->actingAs($this->user)->getJson('/api/dashboard/calendar')->assertOk()->json())
            ->keyBy('social_account_id');

        $this->assertSame('Brand', $events[$brand->id]['account_name']);
        $this->assertSame('plainuser', $events[$plain->id]['account_name']);
        $this->assertSame('tiktok', $events[$brand->id]['platform']);
    }

    public function test_dashboard_stats_include_instagram(): void
    {
        $ig = $this->account('instagram', 'ig-1');
        $post = $this->videoPost();
        $post->targets()->create(['social_account_id' => $ig->id, 'status' => 'published', 'published_at' => now()]);

        $this->actingAs($this->user)->getJson('/api/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('instagram_count', 1);
    }

    // ── creator info ────────────────────────────────────────────────────────

    public function test_creator_info_uses_the_requested_account(): void
    {
        $this->account('tiktok', 'tt-a', ['access_token' => 'token-a', 'account_name' => 'A']);
        $b = $this->account('tiktok', 'tt-b', ['access_token' => 'token-b', 'account_name' => 'B']);

        Http::fake(['https://open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response([
            'data' => ['privacy_level_options' => ['SELF_ONLY']],
            'error' => ['code' => 'ok', 'message' => ''],
        ], 200)]);

        $this->actingAs($this->user)->getJson("/api/tiktok/creator-info?account_id={$b->id}")
            ->assertOk()
            ->assertJsonPath('data.nickname', 'B');

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token-b'));
    }

    public function test_creator_info_for_foreign_account_is_not_found(): void
    {
        $foreign = $this->account('tiktok', 'tt-x', [], User::factory()->create());

        $this->actingAs($this->user)->getJson("/api/tiktok/creator-info?account_id={$foreign->id}")
            ->assertNotFound();
    }

    // ── PATCH /social-accounts/{id} ─────────────────────────────────────────

    public function test_label_and_default_can_be_updated(): void
    {
        $a = $this->account('tiktok', 'tt-a', ['is_default' => true]);
        $b = $this->account('tiktok', 'tt-b');
        $yt = $this->account('youtube', 'yt-a', ['is_default' => true]);

        $this->actingAs($this->user)->patchJson("/api/social-accounts/{$b->id}", [
            'label' => '  Brand  ',
            'is_default' => true,
        ])->assertOk()
            ->assertJsonPath('data.label', 'Brand')
            ->assertJsonPath('data.display_name', 'Brand')
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($a->fresh()->is_default, 'previous TikTok default is cleared');
        $this->assertTrue($yt->fresh()->is_default, 'other platforms are untouched');

        $this->actingAs($this->user)->patchJson("/api/social-accounts/{$b->id}", ['label' => ''])
            ->assertOk()->assertJsonPath('data.label', null);
    }

    public function test_cannot_update_another_users_account(): void
    {
        $foreign = $this->account('tiktok', 'tt-x', [], User::factory()->create());

        $this->actingAs($this->user)->patchJson("/api/social-accounts/{$foreign->id}", ['label' => 'mine'])
            ->assertNotFound();
    }
}
