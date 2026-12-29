<?php

namespace Tests\Feature;

use App\Jobs\SchedulePostJob;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserRestriction;
use App\Modules\Admin\Authorization\Permissions;
use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Models\Role;
use App\Services\SocialAccounts\AccountConnectionException;
use App\Services\SocialAccounts\AccountConnectionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:4300';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        config(['admin.origin' => self::ORIGIN]);
    }

    /** Signs an administrator of the given role in, past both factors. */
    private function actingAsAdmin(string $role = Permissions::SUPER_ADMIN): self
    {
        $this->admin = Admin::create(['name' => 'Staff', 'email' => fake()->unique()->safeEmail(), 'password' => 'correct-horse-battery']);
        $this->admin->roles()->attach(Role::where('key', $role)->firstOrFail());
        $this->admin->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => (new Google2FA)->generateSecretKey(32)])->save();

        Auth::forgetGuards();
        $this->withSession([
            Auth::guard('admin')->getName() => $this->admin->id,
            'admin.version' => 1,
            'admin.signed_in_at' => now()->getTimestamp(),
            'admin.seen_at' => now()->getTimestamp(),
        ]);

        return $this;
    }

    private function api(string $method, string $path, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, "/api/admin/v1/{$path}", $data, ['Origin' => self::ORIGIN, 'X-CSRF-TOKEN' => (string) session()->token()]);
    }

    private function action(User $user, string $action, array $data = []): TestResponse
    {
        // Each authenticator code works once, so move to the next time step.
        DB::table('admins')->update(['mfa_last_used_step' => null]);

        return $this->api('POST', "users/{$user->id}/{$action}", $data + [
            'reason' => 'Reported for spam',
            'code' => (new Google2FA)->getCurrentOtp($this->admin->fresh()->mfa_secret_encrypted),
        ]);
    }

    private function customer(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    private function customerRequest(string $token): TestResponse
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        return $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token}"]);
    }

    public function test_suspending_blocks_sign_in_and_existing_tokens_until_reactivated(): void
    {
        $user = $this->customer();
        $token = $user->createToken('t')->plainTextToken;
        $this->customerRequest($token)->assertOk();

        $this->actingAsAdmin('moderator');
        $this->action($user, 'suspend')->assertOk()->assertJsonPath('status', 'suspended');

        $this->customerRequest($token)->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(403);
        // A wrong password says nothing about the restriction.
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'nope-nope'])->assertStatus(422);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'user.suspended', 'target_id' => $user->id, 'reason' => 'Reported for spam', 'admin_id' => $this->admin->id,
        ]);

        $this->actingAsAdmin();
        $this->action($user, 'reactivate', ['reason' => 'Appeal accepted'])->assertOk()->assertJsonPath('status', 'active');
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        // History is kept.
        $this->assertDatabaseHas('user_restrictions', ['user_id' => $user->id, 'revoke_reason' => 'Appeal accepted']);
    }

    public function test_a_surviving_token_is_still_refused(): void
    {
        $user = $this->customer();
        $this->actingAsAdmin();
        $this->action($user, 'ban')->assertOk()->assertJsonPath('status', 'banned');

        $this->customerRequest($user->createToken('late')->plainTextToken)->assertUnauthorized();
    }

    public function test_suspensions_can_expire_and_bans_replace_them(): void
    {
        $user = $this->customer();
        $this->actingAsAdmin();
        $this->action($user, 'suspend', ['expires_at' => now()->addDay()->toIso8601String()])->assertOk();

        $this->travel(2)->days();
        $this->assertSame('active', $user->accountStatus());
        $this->travelBack();

        $this->action($user, 'suspend')->assertStatus(409);
        $this->action($user, 'ban')->assertOk();
        $this->action($user, 'suspend')->assertStatus(409);
        $this->action($user, 'reactivate')->assertStatus(409);
        $this->action($user, 'unban')->assertOk()->assertJsonPath('status', 'active');
    }

    public function test_account_actions_need_a_reason_and_a_valid_authenticator_code(): void
    {
        $user = $this->customer();
        $this->actingAsAdmin();

        $this->action($user, 'suspend', ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->action($user, 'suspend', ['code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertSame(0, UserRestriction::count());
    }

    public function test_only_super_admins_and_moderators_can_restrict(): void
    {
        $user = $this->customer();

        foreach (['support', 'billing', 'developer'] as $role) {
            $this->actingAsAdmin($role);
            foreach (['suspend', 'ban', 'reactivate', 'unban'] as $action) {
                $this->action($user, $action)->assertForbidden();
            }
        }

        $this->assertSame(0, UserRestriction::count());
    }

    public function test_customers_cannot_reach_the_user_endpoints(): void
    {
        $user = $this->customer();
        $headers = ['Origin' => self::ORIGIN, 'Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

        $this->getJson('/api/admin/v1/users', $headers)->assertUnauthorized();
        $this->getJson("/api/admin/v1/users/{$user->id}", $headers)->assertUnauthorized();
        $this->getJson('/api/admin/v1/dashboard/overview', $headers)->assertUnauthorized();
    }

    public function test_each_role_sees_only_its_own_parts_of_an_account(): void
    {
        $user = $this->customer();
        $access = [
            // subscriptions, payments, publishing, activity
            'support' => [200, 403, 200, 200],
            'billing' => [200, 200, 403, 403],
            'moderator' => [403, 403, 403, 200],
            'developer' => [403, 403, 200, 403],
            'super_admin' => [200, 200, 200, 200],
        ];

        foreach ($access as $role => $statuses) {
            $this->actingAsAdmin($role);
            foreach (['subscriptions', 'payments', 'publishing', 'activity'] as $i => $section) {
                $this->assertSame($statuses[$i], $this->api('GET', "users/{$user->id}/{$section}")->status(), "{$role} {$section}");
            }
        }
    }

    public function test_limited_roles_get_basic_fields_and_cannot_filter_on_the_rest(): void
    {
        $user = $this->customer();
        $this->actingAsAdmin('developer');

        $row = $this->api('GET', 'users')->assertOk()->json('data.0');
        $this->assertSame(['id', 'name', 'email', 'plan'], array_keys($row));
        $this->assertArrayNotHasKey('restriction', $this->api('GET', "users/{$user->id}")->json());
        $this->api('GET', 'users?status=banned')->assertForbidden();
        $this->api('GET', 'users?sort=last_active_at')->assertForbidden();
    }

    public function test_search_and_filters(): void
    {
        $sara = $this->customer(['name' => 'Sara Ali', 'email' => 'sara@example.test']);
        $omar = $this->customer(['name' => 'Omar 100%', 'email' => 'omar@example.test']);
        $omar->restrictions()->create(['type' => 'ban', 'reason' => 'x', 'admin_id' => $this->actingAsAdmin()->admin->id]);
        DB::table('users')->where('id', $sara->id)->update(['last_active_at' => now()]);

        $ids = fn (string $query) => collect($this->api('GET', "users?{$query}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$sara->id], $ids('search=sara@'));
        $this->assertSame([$sara->id], $ids("search={$sara->id}"));
        $this->assertSame([$omar->id], $ids('search='.urlencode('100%')));
        $this->assertSame([], $ids('search='.urlencode('%sara')));
        $this->assertSame([$omar->id], $ids('status=banned'));
        $this->assertSame([$sara->id], $ids('status=active'));
        $this->assertSame([$sara->id], $ids('activity=active_7'));
        $this->assertSame([$omar->id], $ids('activity=inactive_30'));
        $this->assertSame([$omar->id, $sara->id], $ids('sort=name&direction=asc'));
    }

    public function test_publishing_history_never_contains_tokens(): void
    {
        $user = $this->customer();
        $account = SocialAccount::factory()->create(['user_id' => $user->id, 'access_token' => 'SECRET-ACCESS', 'refresh_token' => 'SECRET-REFRESH']);
        $post = Post::factory()->create(['user_id' => $user->id]);
        PostTarget::factory()->create([
            'post_id' => $post->id, 'social_account_id' => $account->id, 'status' => 'failed',
            'error_message' => 'GET https://graph.example/x?access_token=SECRET-IN-URL&a=1 failed',
        ]);

        $body = $this->actingAsAdmin()->api('GET', "users/{$user->id}/publishing")->assertOk()->getContent();

        $this->assertStringNotContainsString('SECRET', $body);
        $this->assertStringContainsString('[redacted]', $body);
    }

    public function test_scheduled_posts_are_held_while_restricted_and_resume_after(): void
    {
        Bus::fake();
        $user = $this->customer();
        $account = SocialAccount::factory()->create(['user_id' => $user->id]);
        $post = Post::factory()->create(['user_id' => $user->id, 'status' => 'scheduled', 'scheduled_at' => now()->subMinute()]);
        $target = PostTarget::factory()->create(['post_id' => $post->id, 'social_account_id' => $account->id, 'status' => 'pending']);
        $this->actingAsAdmin();
        $this->action($user, 'suspend')->assertOk();

        $this->artisan('postar:publish-scheduled')->assertSuccessful();
        Bus::assertNotDispatched(SchedulePostJob::class);

        // A job queued before the suspension must not publish either.
        (new SchedulePostJob($target->id))->handle();
        $this->assertSame('pending', $target->fresh()->status);

        $this->action($user, 'reactivate')->assertOk();
        $this->artisan('postar:publish-scheduled')->assertSuccessful();
        Bus::assertDispatched(SchedulePostJob::class);
    }

    public function test_a_platform_cannot_be_connected_while_restricted(): void
    {
        $user = $this->customer();
        $this->actingAsAdmin();
        $this->action($user, 'ban')->assertOk();

        $this->expectException(AccountConnectionException::class);
        app(AccountConnectionGuard::class)->assertCanConnect($user, 'tiktok', 'new-id');
    }

    public function test_sign_ins_and_new_posts_count_as_activity(): void
    {
        $user = $this->customer();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

        $this->assertNotNull($user->fresh()->last_login_at);
        $this->travel(1)->days();
        Post::factory()->create(['user_id' => $user->id]);
        $this->assertSame(2, DB::table('user_activity_days')->where('user_id', $user->id)->count());
    }

    public function test_overview_numbers_follow_their_definitions(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $recent = $this->customer();
        $old = $this->customer(['created_at' => now()->subDays(40)]);
        DB::table('user_activity_days')->insert([
            ['user_id' => $recent->id, 'date' => now()->toDateString()],
            ['user_id' => $old->id, 'date' => now()->subDays(40)->toDateString()],
        ]);
        foreach (['active' => $recent, 'trialing' => $old] as $status => $user) {
            DB::table('subscriptions')->insert([
                'user_id' => $user->id, 'billable_id' => $user->id, 'billable_type' => User::class, 'type' => 'default',
                'paddle_id' => "sub_{$status}", 'paddle_subscription_id' => "sub_{$status}", 'paddle_plan_id' => 'pri_x',
                'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $account = SocialAccount::factory()->create(['user_id' => $recent->id]);
        foreach (['published', 'published', 'published', 'failed'] as $status) {
            $post = Post::factory()->create(['user_id' => $recent->id]);
            PostTarget::factory()->create([
                'post_id' => $post->id, 'social_account_id' => $account->id, 'status' => $status,
                'published_at' => $status === 'published' ? now() : null,
            ]);
        }

        $this->actingAsAdmin('support');
        $this->api('GET', 'dashboard/overview')->assertOk()->assertJsonPath('cards', [
            'total_users' => 2, 'new_users' => 1, 'active_users' => 1,
            'active_subscriptions' => 2, 'paid_subscriptions' => 1,
            'published' => 3, 'failed' => 1, 'complimentary' => 0, 'success_rate' => 75,
        ])->assertJsonCount(30, 'days');

        $this->api('GET', 'dashboard/overview?range=today')->assertJsonCount(1, 'days');
        $this->api('GET', 'dashboard/overview?range=90d')->assertJsonPath('cards.new_users', 2)->assertJsonPath('cards.active_users', 2);
        $this->api('GET', 'dashboard/overview?range=custom')->assertStatus(422);
        $this->api('GET', 'dashboard/overview?range=custom&from=2020-01-01&to=2026-01-01')->assertStatus(422);
    }
}
