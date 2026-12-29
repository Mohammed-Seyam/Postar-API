<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Admin\Audit\AdminAuditLog;
use App\Modules\Admin\Authentication\TotpService;
use App\Modules\Admin\Authorization\Permissions;
use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use LogicException;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    private const ORIGIN = 'http://localhost:4300';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        config(['admin.origin' => self::ORIGIN]);
    }

    private function admin(string $role = Permissions::SUPER_ADMIN, bool $enrolled = true): Admin
    {
        $admin = Admin::create(['name' => 'Owner', 'email' => fake()->unique()->safeEmail(), 'password' => self::PASSWORD]);
        $admin->roles()->attach(Role::where('key', $role)->firstOrFail());

        if ($enrolled) {
            $admin->forceFill(['mfa_enabled' => true, 'mfa_secret_encrypted' => (new Google2FA)->generateSecretKey(32)])->save();
        }

        return $admin->fresh();
    }

    private function api(string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        // Guards cache the user between requests in a test; real requests do not.
        Auth::forgetGuards();

        return $this->json($method, "/api/admin/v1/{$path}", $data, $headers + [
            'Origin' => self::ORIGIN,
            'X-CSRF-TOKEN' => (string) session()->token(),
        ]);
    }

    private function totp(Admin $admin): string
    {
        return (new Google2FA)->getCurrentOtp($admin->mfa_secret_encrypted);
    }

    private function passwordStep(Admin $admin, string $password = self::PASSWORD): TestResponse
    {
        $this->api('GET', 'auth/csrf');

        return $this->api('POST', 'auth/login', ['email' => $admin->email, 'password' => $password]);
    }

    private function signIn(Admin $admin): TestResponse
    {
        $this->passwordStep($admin)->assertOk();

        return $this->api('POST', 'auth/mfa/verify', ['code' => $this->totp($admin)])->assertOk();
    }

    public function test_password_alone_does_not_sign_in(): void
    {
        $this->passwordStep($this->admin())->assertOk()->assertJson(['mfa_required' => true, 'mfa_enrolled' => true]);

        $this->api('GET', 'auth/me')->assertUnauthorized();
        $this->api('GET', 'audit-logs')->assertUnauthorized();
    }

    public function test_password_and_totp_sign_in_and_are_audited(): void
    {
        $admin = $this->admin();

        $this->signIn($admin)->assertJsonPath('admin.email', $admin->email);

        $this->api('GET', 'auth/me')->assertOk()->assertJsonPath('roles.0', 'super_admin');
        $this->assertDatabaseHas('admin_audit_logs', ['admin_id' => $admin->id, 'action' => 'admin.login']);
    }

    public function test_first_sign_in_enrols_mfa_and_issues_recovery_codes_once(): void
    {
        $admin = $this->admin(enrolled: false);
        $this->passwordStep($admin)->assertJson(['mfa_enrolled' => false]);

        $secret = $this->api('POST', 'auth/mfa/setup')->assertOk()->json('secret');
        $codes = $this->api('POST', 'auth/mfa/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()->json('recovery_codes');

        $this->assertCount(10, $codes);
        $this->assertTrue($admin->fresh()->mfa_enabled);
        $this->assertNotSame($secret, DB::table('admins')->value('mfa_secret_encrypted'));
        $this->assertDatabaseMissing('admin_mfa_recovery_codes', ['code_hash' => $codes[0]]);
    }

    public function test_an_enrolled_account_cannot_be_re_enrolled_with_the_password(): void
    {
        $this->passwordStep($this->admin());

        $this->api('POST', 'auth/mfa/setup')->assertStatus(409);
    }

    public function test_a_totp_code_works_only_once(): void
    {
        $admin = $this->admin();
        $code = $this->totp($admin);
        $this->passwordStep($admin);
        $this->api('POST', 'auth/mfa/verify', ['code' => $code])->assertOk();
        $this->api('POST', 'auth/logout')->assertOk();

        $this->passwordStep($admin);
        $this->api('POST', 'auth/mfa/verify', ['code' => $code])->assertStatus(422);
    }

    public function test_a_recovery_code_works_only_once(): void
    {
        $admin = $this->admin();
        $code = app(TotpService::class)->issueRecoveryCodes($admin)[0];

        $this->passwordStep($admin);
        $this->api('POST', 'auth/mfa/recovery', ['code' => $code])->assertOk();
        $this->api('POST', 'auth/logout')->assertOk();

        $this->passwordStep($admin);
        $this->api('POST', 'auth/mfa/recovery', ['code' => $code])->assertStatus(422);
    }

    public function test_wrong_codes_are_throttled(): void
    {
        $admin = $this->admin();
        $this->passwordStep($admin);

        foreach (range(1, 5) as $i) {
            $this->api('POST', 'auth/mfa/verify', ['code' => '000000'])->assertStatus(422);
        }

        $this->api('POST', 'auth/mfa/verify', ['code' => $this->totp($admin)])->assertStatus(429);
    }

    public function test_wrong_passwords_are_recorded_and_throttled(): void
    {
        $admin = $this->admin();

        foreach (range(1, 5) as $i) {
            $this->passwordStep($admin, 'wrong-password')->assertStatus(422);
        }

        $this->passwordStep($admin)->assertStatus(429);
        $this->assertDatabaseHas('admin_security_events', ['event' => 'login_failed', 'email' => $admin->email]);
    }

    public function test_a_disabled_administrator_cannot_sign_in_or_keep_a_session(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        $admin->forceFill(['is_active' => false])->save();

        $this->api('GET', 'auth/me')->assertUnauthorized();
        $this->passwordStep($admin)->assertStatus(422);
    }

    public function test_revoking_sessions_ends_older_ones(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        $admin->increment('session_version');

        $this->api('GET', 'auth/me')->assertUnauthorized();
    }

    public function test_sessions_expire_when_idle(): void
    {
        $this->signIn($this->admin());

        $this->travel(31)->minutes();

        $this->api('GET', 'auth/me')->assertUnauthorized();
    }

    public function test_sessions_have_an_absolute_limit_even_when_active(): void
    {
        $this->signIn($this->admin());

        foreach (range(1, 24) as $i) {
            $this->travel(20)->minutes();
            $this->api('GET', 'auth/me')->assertOk();
        }

        $this->travel(20)->minutes();
        $this->api('GET', 'auth/me')->assertUnauthorized();
    }

    public function test_the_session_cookie_is_strict_http_only_and_host_only(): void
    {
        // The array driver used by tests never sends a cookie.
        config(['session.driver' => 'database']);

        $cookie = collect($this->api('GET', 'auth/csrf')->headers->getCookies())
            ->firstWhere(fn ($c) => $c->getName() === 'postar_admin_session');

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());
    }

    public function test_other_origins_are_refused_even_with_a_valid_session(): void
    {
        $this->signIn($this->admin());

        $this->api('GET', 'auth/me', headers: ['Origin' => 'https://app.postar.blog'])->assertForbidden();
        Auth::forgetGuards();
        $this->getJson('/api/admin/v1/auth/me')->assertForbidden();
    }

    public function test_changes_need_the_csrf_token(): void
    {
        $this->signIn($this->admin());

        $this->api('POST', 'auth/logout', headers: ['X-CSRF-TOKEN' => 'wrong'])->assertStatus(419);
        $this->api('GET', 'auth/me')->assertOk();
    }

    public function test_customers_cannot_reach_admin_endpoints(): void
    {
        $token = User::factory()->create()->createToken('customer')->plainTextToken;

        $this->api('GET', 'auth/me', headers: ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->api('GET', 'audit-logs', headers: ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }

    public function test_an_admin_session_does_not_work_on_customer_endpoints(): void
    {
        $this->signIn($this->admin());
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->getJson('/api/auth/me', ['Origin' => self::ORIGIN])->assertUnauthorized();
    }

    public function test_only_permitted_roles_can_read_the_audit_log(): void
    {
        foreach (['support', 'billing', 'moderator', 'developer'] as $role) {
            $this->signIn($this->admin($role));
            $this->api('GET', 'audit-logs')->assertForbidden();
            $this->api('POST', 'auth/logout')->assertOk();
        }

        $this->signIn($this->admin());
        $this->api('GET', 'audit-logs')->assertOk()->assertJsonStructure(['data' => [['action', 'admin']]]);
    }

    public function test_support_cannot_grant_and_developers_cannot_touch_payments(): void
    {
        $this->assertFalse($this->admin('support')->hasPermission('subscriptions.grant'));
        $this->assertFalse($this->admin('developer')->hasPermission('payments.view'));
        $this->assertFalse($this->admin('developer')->hasPermission('payments.reconcile'));
        $this->assertTrue($this->admin()->hasPermission('admins.manage'));
    }

    public function test_every_admin_route_outside_auth_declares_a_permission(): void
    {
        $public = ['csrf', 'login', 'mfa/setup', 'mfa/confirm', 'mfa/verify', 'mfa/recovery'];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/admin/')) {
                continue;
            }

            $path = str_replace('api/admin/v1/', '', $route->uri());
            $middleware = $route->gatherMiddleware();
            $this->assertContains('admin', $middleware, $path);

            if (in_array(str_replace('auth/', '', $path), $public, true)) {
                continue;
            }

            $this->assertContains('admin.auth', $middleware, $path);

            if (! str_starts_with($path, 'auth/')) {
                $this->assertNotEmpty(preg_grep('/^can:/', $middleware), "{$path} declares no permission");
            }
        }
    }

    public function test_audit_records_cannot_be_changed_or_deleted(): void
    {
        $this->signIn($this->admin());
        $record = AdminAuditLog::firstOrFail();

        $this->assertThrows(fn () => $record->update(['action' => 'x']), LogicException::class);
        $this->assertThrows(fn () => $record->delete(), LogicException::class);
    }

    public function test_the_first_administrator_is_created_from_the_command_line(): void
    {
        $this->artisan('admin:create', ['email' => 'Owner@Example.com', '--name' => 'Owner'])
            ->expectsQuestion('Password (at least 12 characters)', self::PASSWORD)
            ->expectsQuestion('Repeat the password', self::PASSWORD)
            ->assertSuccessful();

        $admin = Admin::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue($admin->isSuperAdmin());
        $this->assertFalse($admin->mfa_enabled);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'admin.created', 'admin_id' => null]);
    }
}
