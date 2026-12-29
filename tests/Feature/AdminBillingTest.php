<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\SubscriptionAdjustment;
use App\Models\User;
use App\Modules\Admin\Authorization\Permissions;
use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminBillingTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:4300';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        config([
            'admin.origin' => self::ORIGIN,
            'paddle.prices' => [
                'creator_monthly' => 'pri_cm', 'creator_yearly' => 'pri_cy',
                'pro_monthly' => 'pri_pm', 'pro_yearly' => 'pri_py',
            ],
        ]);
    }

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

        return $this->json($method, '/api/admin/v1/'.$path, $data, ['Origin' => self::ORIGIN, 'X-CSRF-TOKEN' => (string) session()->token()]);
    }

    /** A state-changing request with a fresh code and a reason. */
    private function action(string $path, array $data = []): TestResponse
    {
        DB::table('admins')->update(['mfa_last_used_step' => null]);
        Cache::flush();

        return $this->api('POST', $path, $data + [
            'reason' => 'Support ticket 4411',
            'code' => (new Google2FA)->getCurrentOtp($this->admin->fresh()->mfa_secret_encrypted),
        ]);
    }

    private function grant(User $user, array $data = []): TestResponse
    {
        return $this->action('subscriptions/grant', $data + [
            'user_id' => $user->id, 'plan_id' => 3, 'days' => 30, 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function paidSubscription(User $user, string $price = 'pri_cm', string $status = 'active'): Subscription
    {
        $subscription = Subscription::create([
            'user_id' => $user->id, 'billable_id' => $user->id, 'billable_type' => User::class,
            'type' => 'default', 'paddle_id' => 'sub_'.Str::random(8), 'paddle_plan_id' => $price,
            'status' => $status, 'current_period_end' => now()->addMonth(),
        ]);
        $subscription->update(['paddle_subscription_id' => $subscription->paddle_id]);
        $user->forceFill(['plan_id' => Subscription::mapPaddlePlanId($price)])->save();

        return $subscription;
    }

    public function test_a_grant_gives_the_plan_without_inventing_a_payment(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);

        $this->actingAsAdmin('billing')->grant($user)->assertCreated()->assertJsonPath('status', 'complimentary');

        $this->assertSame(3, (int) $user->refresh()->plan_id);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'subscription.granted']);
    }

    public function test_the_same_request_cannot_grant_twice(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $key = (string) Str::uuid();
        $this->actingAsAdmin();

        $this->grant($user, ['idempotency_key' => $key])->assertCreated();
        $this->grant($user, ['idempotency_key' => $key])->assertCreated();
        $this->grant($user)->assertStatus(409);

        $this->assertDatabaseCount('subscription_adjustments', 1);
    }

    public function test_granting_needs_permission_a_fresh_code_and_a_useful_case(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);

        $this->actingAsAdmin('support')->grant($user)->assertForbidden();
        $this->actingAsAdmin('billing')->grant($user, ['code' => '000000'])->assertStatus(422);

        $this->paidSubscription($user, 'pri_pm');
        $this->grant($user, ['plan_id' => 2])->assertStatus(422);

        $this->assertDatabaseCount('subscription_adjustments', 0);
    }

    public function test_paddle_events_cannot_take_away_a_grant(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $this->actingAsAdmin()->grant($user)->assertCreated();

        $user->refresh()->forceFill(['plan_id' => 1])->save();

        $this->assertSame(3, (int) $user->refresh()->plan_id);
    }

    public function test_an_expired_grant_falls_back_to_the_paid_plan(): void
    {
        $user = User::factory()->create();
        $this->paidSubscription($user, 'pri_cm');
        $this->actingAsAdmin()->grant($user)->assertCreated();

        $this->travel(31)->days();
        $this->artisan('entitlements:apply')->assertSuccessful();

        $this->assertSame(2, (int) $user->refresh()->plan_id);
    }

    public function test_a_future_grant_starts_on_its_date(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $this->actingAsAdmin()->grant($user, ['starts_at' => now()->addDays(3)->toDateString()])
            ->assertJsonPath('status', 'pending');
        $this->assertSame(1, (int) $user->refresh()->plan_id);

        $this->travel(4)->days();
        $this->artisan('entitlements:apply')->assertSuccessful();

        $this->assertSame(3, (int) $user->refresh()->plan_id);
    }

    public function test_extending_and_revoking_a_grant(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $this->actingAsAdmin('billing')->grant($user)->assertCreated();
        $grant = SubscriptionAdjustment::firstOrFail();
        $ends = $grant->ends_at->copy();

        $this->action("grants/{$grant->id}/extend", ['days' => 10])->assertOk();
        $this->assertTrue($grant->refresh()->ends_at->equalTo($ends->addDays(10)));

        $this->action("grants/{$grant->id}/revoke")->assertOk();
        $this->assertSame(1, (int) $user->refresh()->plan_id);
        $this->action("grants/{$grant->id}/revoke")->assertStatus(409);
    }

    public function test_the_customer_billing_page_shows_a_grant_as_complimentary(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $this->actingAsAdmin()->grant($user)->assertCreated();
        Auth::forgetGuards();

        $this->actingAs($user->refresh(), 'sanctum')->getJson('/api/subscription/billing')
            ->assertOk()
            ->assertJsonPath('status', 'complimentary')
            ->assertJsonPath('subscribed', false)
            ->assertJsonPath('price', null);
    }

    public function test_cancelling_tells_paddle_first(): void
    {
        $user = User::factory()->create();
        $subscription = $this->paidSubscription($user);
        Http::fake(['*/cancel' => Http::sequence()->push([], 500)->push(['data' => []])]);
        $this->actingAsAdmin('billing');

        $this->action("subscriptions/{$subscription->id}/cancel", ['mode' => 'immediately'])->assertStatus(502);
        $this->assertSame('active', $subscription->refresh()->status);

        $this->action("subscriptions/{$subscription->id}/cancel", ['mode' => 'immediately'])->assertOk();
        $this->assertSame('canceled', $subscription->refresh()->status);
        $this->assertSame(1, (int) $user->refresh()->plan_id);
    }

    /** What Paddle would answer for a payment whose webhook never arrived. */
    private function fakePaddle(User $user, array $transaction = [], array $adjustments = []): void
    {
        $custom = ['userId' => $user->id];
        $items = [['price' => ['id' => 'pri_pm'], 'quantity' => 1, 'product' => ['id' => 'pro_1']]];

        Http::fake([
            '*/transactions/*' => Http::response(['data' => $transaction + [
                'id' => 'txn_abc', 'status' => 'completed', 'custom_data' => $custom, 'items' => $items,
                'subscription_id' => 'sub_abc', 'currency_code' => 'USD',
                'details' => ['totals' => ['total' => '123400', 'tax' => '0']],
            ]]),
            '*/adjustments*' => Http::response(['data' => $adjustments]),
            '*/subscriptions/*' => Http::response(['data' => [
                'id' => 'sub_abc', 'status' => 'active', 'custom_data' => $custom, 'items' => $items,
                'current_billing_period' => ['ends_at' => now()->addMonth()->toIso8601String()],
            ]]),
        ]);
    }

    public function test_reconciliation_activates_a_paid_user_once(): void
    {
        $user = User::factory()->create(['plan_id' => 1]);
        $this->fakePaddle($user);
        $this->actingAsAdmin('billing');

        $this->action('payments/reconcile', ['transaction_id' => 'txn_abc'])->assertOk()->assertJsonPath('outcome', 'activated');
        $this->action('payments/reconcile', ['transaction_id' => 'txn_abc'])->assertOk()->assertJsonPath('outcome', 'already_active');

        $this->assertSame(3, (int) $user->refresh()->plan_id);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseHas('transactions', ['total' => '1234.00']);
        $this->assertDatabaseCount('payment_reconciliations', 2);
    }

    public function test_reconciliation_refuses_what_paddle_does_not_back(): void
    {
        $this->actingAsAdmin('billing');
        $cases = [
            'not paid' => [['status' => 'ready'], []],
            'unknown price' => [['items' => [['price' => ['id' => 'pri_other']]]], []],
            'nobody' => [['custom_data' => []], []],
            'refunded' => [[], [['action' => 'refund', 'status' => 'approved']]],
        ];

        foreach ($cases as $name => [$transaction, $adjustments]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $user = User::factory()->create(['plan_id' => 1]);
            $this->fakePaddle($user, $transaction, $adjustments);

            $this->action('payments/reconcile', ['transaction_id' => 'txn_abc'])->assertJsonPath('outcome', 'refused');
            $this->assertSame(1, (int) $user->refresh()->plan_id, $name);
        }

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_reconciliation_changes_nothing_when_paddle_is_down(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $this->actingAsAdmin('billing')->action('payments/reconcile', ['transaction_id' => 'txn_abc'])
            ->assertOk()->assertJsonPath('outcome', 'provider_unavailable');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseHas('payment_reconciliations', ['outcome' => 'provider_unavailable']);
    }

    public function test_lists_and_details_respect_permissions_and_hide_payloads(): void
    {
        $user = User::factory()->create();
        $subscription = $this->paidSubscription($user);
        DB::table('webhook_logs')->insert([
            'event_type' => 'subscription.updated', 'paddle_event_id' => 'evt_1',
            'payload' => json_encode(['data' => ['id' => $subscription->paddle_id, 'secret_marker' => 'do-not-show']]),
            'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transactions')->insert([
            'billable_type' => User::class, 'billable_id' => $user->id, 'paddle_id' => 'txn_1',
            'status' => 'completed', 'total' => '1,234.00', 'tax' => '0.00', 'currency' => 'USD',
            'billed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin('support');
        $this->api('GET', 'subscriptions?status=active')->assertOk()->assertJsonPath('data.0.plan', 'المبدع');
        $this->api('GET', "subscriptions/{$subscription->id}")->assertOk()
            ->assertJsonPath('events.0.event_type', 'subscription.updated')
            ->assertDontSee('do-not-show');
        $this->api('GET', 'payments')->assertForbidden();

        $this->actingAsAdmin('billing');
        $id = $this->api('GET', 'payments?search=txn_1')->assertOk()->json('data.0.id');
        $this->api('GET', "payments/{$id}")->assertOk()->assertJsonPath('payment.paddle_id', 'txn_1');
        $this->api('GET', 'dashboard/overview')->assertOk()->assertJsonPath('revenue.USD', '1234.00');
    }
}
