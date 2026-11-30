<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\User;
use App\Services\SocialAccounts\AccountConnectionException;
use App\Services\SocialAccounts\AccountConnectionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 1 of docs/MULTI_ACCOUNT_PLAN.md: connecting several accounts on the
 * same platform, plan-limit and "already linked" rules, OAuth URL tweaks.
 */
class MultiAccountConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const YOUTUBE_SCOPES = 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly https://www.googleapis.com/auth/userinfo.email';

    private function userWithCap(int $maxAccounts): User
    {
        $user = User::factory()->create();
        DB::table('plans')->where('id', $user->plan_id)->update(['max_social_accounts' => $maxAccounts]);

        return $user->fresh();
    }

    private function linkAccount(User $user, string $platform, string $externalId, array $extra = []): SocialAccount
    {
        return SocialAccount::factory()->create(array_merge([
            'user_id' => $user->id,
            'platform' => $platform,
            'platform_user_id' => $externalId,
        ], $extra));
    }

    // ── TikTok ──────────────────────────────────────────────────────────────

    private function tiktokCallback(User $user, string $openId)
    {
        Http::fake([
            'https://open.tiktokapis.com/v2/oauth/token/' => Http::response([
                'open_id' => $openId,
                'access_token' => "token-{$openId}",
                'refresh_token' => "refresh-{$openId}",
                'expires_in' => 86400,
                'refresh_expires_in' => 2592000,
                'scope' => 'user.info.basic,user.info.profile,video.publish,video.list',
            ], 200),
            'https://open.tiktokapis.com/v2/user/info/*' => Http::response([
                'data' => ['user' => [
                    'open_id' => $openId,
                    'display_name' => "Name {$openId}",
                    'username' => $openId,
                    'avatar_url' => 'https://example.com/a.jpg',
                ]],
                'error' => ['code' => 'ok', 'message' => ''],
            ], 200),
        ]);

        $state = Crypt::encrypt([
            'user_id' => $user->id,
            'ts' => time(),
            'nonce' => 'n',
            'code_verifier' => 'v',
        ]);

        return $this->get('/api/auth/tiktok/callback?'.http_build_query(['code' => 'c', 'state' => $state]));
    }

    public function test_second_tiktok_account_is_added_as_a_new_row(): void
    {
        $user = $this->userWithCap(3);
        $first = $this->linkAccount($user, 'tiktok', 'open-brand');

        $response = $this->tiktokCallback($user, 'open-personal');

        $second = SocialAccount::where('platform_user_id', 'open-personal')->firstOrFail();
        $response->assertRedirect(config('app.frontend_url')."/app/accounts?connected=tiktok&account={$second->id}");

        $this->assertSame(2, $user->socialAccounts()->forPlatform('tiktok')->count());
        $this->assertSame('access_token_secret', $first->fresh()->access_token, 'first account must be untouched');
    }

    public function test_new_account_at_plan_limit_is_rejected(): void
    {
        $user = $this->userWithCap(2);
        $this->linkAccount($user, 'tiktok', 'open-a');
        $this->linkAccount($user, 'youtube', 'channel-a');

        $this->tiktokCallback($user, 'open-new')
            ->assertRedirect(config('app.frontend_url').'/app/accounts?error=plan_limit_reached');

        $this->assertDatabaseMissing('social_accounts', ['platform_user_id' => 'open-new']);
    }

    public function test_reconnecting_existing_account_at_plan_limit_succeeds(): void
    {
        $user = $this->userWithCap(2);
        $existing = $this->linkAccount($user, 'tiktok', 'open-a');
        $this->linkAccount($user, 'youtube', 'channel-a');

        $this->tiktokCallback($user, 'open-a')
            ->assertRedirect(config('app.frontend_url')."/app/accounts?connected=tiktok&account={$existing->id}&reconnected=1");

        $this->assertSame('token-open-a', $existing->fresh()->access_token);
        $this->assertSame(2, $user->socialAccounts()->count());
    }

    public function test_restoring_soft_unlinked_account_at_plan_limit_succeeds(): void
    {
        $user = $this->userWithCap(2);
        $this->linkAccount($user, 'tiktok', 'open-a');
        $this->linkAccount($user, 'youtube', 'channel-a');
        $unlinked = $this->linkAccount($user, 'tiktok', 'open-old');
        $unlinked->delete();

        // Both slots are used by connected accounts, but this one already belongs
        // to the user, so restoring it is allowed (matches "reconnect" semantics).
        $this->tiktokCallback($user, 'open-old')->assertRedirectContains('reconnected=1');

        $this->assertFalse($unlinked->fresh()->trashed());
    }

    public function test_tiktok_account_soft_unlinked_by_another_user_cannot_be_linked(): void
    {
        $owner = $this->userWithCap(3);
        $this->linkAccount($owner, 'tiktok', 'open-shared')->delete();

        $user = $this->userWithCap(3);

        $this->tiktokCallback($user, 'open-shared')
            ->assertRedirect(config('app.frontend_url').'/app/accounts?error=tiktok_already_linked');

        $this->assertSame(0, $user->socialAccounts()->withTrashed()->count());
    }

    // ── YouTube ─────────────────────────────────────────────────────────────

    private function youtubeCallback(User $user, string $channelId)
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => "yt-token-{$channelId}",
                'refresh_token' => 'yt-refresh',
                'expires_in' => 3600,
                'scope' => self::YOUTUBE_SCOPES,
            ], 200),
            'https://www.googleapis.com/oauth2/v2/userinfo' => Http::response(['email' => 'me@example.com'], 200),
            'https://youtube.googleapis.com/youtube/v3/channels*' => Http::response([
                'items' => [[
                    'id' => $channelId,
                    'snippet' => ['title' => "Channel {$channelId}", 'thumbnails' => ['default' => ['url' => 'https://x/y.jpg']]],
                ]],
            ], 200),
        ]);

        $state = Crypt::encrypt(json_encode([
            'user_id' => $user->id,
            'timestamp' => now()->timestamp,
            'nonce' => 'n',
        ]));

        return $this->get('/api/auth/youtube/callback?'.http_build_query(['code' => 'c', 'state' => $state]));
    }

    public function test_second_youtube_channel_is_added_as_a_new_row(): void
    {
        $user = $this->userWithCap(2);
        $this->linkAccount($user, 'youtube', 'UC-first');

        $this->youtubeCallback($user, 'UC-second')->assertRedirectContains('connected=youtube');

        $this->assertSame(2, $user->socialAccounts()->forPlatform('youtube')->count());
    }

    public function test_new_youtube_channel_at_plan_limit_is_rejected(): void
    {
        $user = $this->userWithCap(2);
        $this->linkAccount($user, 'youtube', 'UC-first');
        $this->linkAccount($user, 'youtube', 'UC-second');

        $this->youtubeCallback($user, 'UC-third')
            ->assertRedirect(config('app.frontend_url').'/app/accounts?error=plan_limit_reached');
    }

    public function test_youtube_redirect_mode_add_drops_login_hint(): void
    {
        $user = User::factory()->create();

        $add = $this->actingAs($user)->getJson('/api/auth/youtube/redirect?mode=add&login_hint=me@example.com')->json('url');
        parse_str(parse_url($add, PHP_URL_QUERY), $addQuery);
        $this->assertArrayNotHasKey('login_hint', $addQuery);
        $this->assertStringContainsString('select_account', $addQuery['prompt']);

        $reconnect = $this->actingAs($user)->getJson('/api/auth/youtube/redirect?mode=reconnect&login_hint=me@example.com')->json('url');
        parse_str(parse_url($reconnect, PHP_URL_QUERY), $reconnectQuery);
        $this->assertSame('me@example.com', $reconnectQuery['login_hint']);
    }

    // ── Instagram ───────────────────────────────────────────────────────────

    public function test_instagram_authorize_url_forces_reauth(): void
    {
        $user = User::factory()->create();

        $url = $this->actingAs($user)->getJson('/api/auth/instagram/redirect')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('true', $query['force_reauth'] ?? null);
    }

    // ── Guard + schema ──────────────────────────────────────────────────────

    public function test_guard_counts_total_accounts_across_platforms(): void
    {
        $user = $this->userWithCap(3);
        $this->linkAccount($user, 'tiktok', 't1');
        $this->linkAccount($user, 'tiktok', 't2');
        $this->linkAccount($user, 'youtube', 'y1');

        $this->expectException(AccountConnectionException::class);
        $this->expectExceptionMessage('plan_limit_reached');

        app(AccountConnectionGuard::class)->assertCanConnect($user, 'instagram', 'ig-new');
    }

    public function test_same_external_account_cannot_exist_twice(): void
    {
        $this->linkAccount($this->userWithCap(3), 'tiktok', 'dup');

        $this->expectException(QueryException::class);
        $this->linkAccount($this->userWithCap(3), 'tiktok', 'dup');
    }

    public function test_display_name_prefers_label_and_scopes_filter(): void
    {
        $user = $this->userWithCap(5);
        $labelled = $this->linkAccount($user, 'tiktok', 't1', ['label' => 'Brand', 'account_name' => 'Real Name']);
        $plain = $this->linkAccount($user, 'tiktok', 't2', ['account_name' => 'Real Name']);
        $this->linkAccount($user, 'tiktok', 't3', ['is_active' => false]);

        $this->assertSame('Brand', $labelled->display_name);
        $this->assertSame('Real Name', $plain->display_name);
        $this->assertSame(2, $user->socialAccounts()->forPlatform('tiktok')->active()->count());

        $json = $this->actingAs($user)->getJson('/api/social-accounts')->assertOk()->json('data');
        $this->assertContains('Brand', array_column($json, 'display_name'));
        $this->assertArrayNotHasKey('access_token', $json[0]);
    }
}
