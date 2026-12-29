<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deleting an account must stop Paddle billing first, and reading the billing
 * page must never write subscription records.
 */
class AccountDeletionBillingTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://sandbox-api.paddle.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['paddle.sandbox' => true, 'paddle.api_key' => 'test_key']);
        Http::preventStrayRequests();

        if (DB::table('plans')->count() === 0) {
            DB::table('plans')->insert([
                ['id' => 1, 'name' => 'free', 'display_name' => 'Free', 'allowed_platforms' => json_encode([])],
                ['id' => 2, 'name' => 'creator', 'display_name' => 'Creator', 'allowed_platforms' => json_encode([])],
                ['id' => 3, 'name' => 'pro', 'display_name' => 'Pro', 'allowed_platforms' => json_encode([])],
            ]);
        }
    }

    private function user(int $planId = 1): User
    {
        $user = User::factory()->create();
        $user->forceFill(['plan_id' => $planId])->save();

        return $user;
    }

    private function subscription(User $user, string $paddleId, string $status = 'active'): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'billable_id' => $user->id,
            'billable_type' => User::class,
            'type' => 'default',
            'paddle_id' => $paddleId,
            'paddle_subscription_id' => $paddleId,
            'status' => $status,
        ]);
    }

    private function customer(User $user, string $paddleId): void
    {
        DB::table('customers')->insert([
            'billable_type' => User::class,
            'billable_id' => $user->id,
            'paddle_id' => $paddleId,
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    private function deleteAccount(User $user): TestResponse
    {
        Cache::put("delete_account_{$user->id}", '123456', now()->addMinutes(10));

        return $this->actingAs($user)->deleteJson('/api/user', ['code' => '123456']);
    }

    /** @return array<string, mixed> */
    private function remoteSubscription(string $id, ?string $userId): array
    {
        return ['id' => $id, 'status' => 'active', 'custom_data' => $userId ? ['userId' => $userId] : null];
    }

    private function assertCancelled(string $subscriptionId): void
    {
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && $request->url() === self::API."/subscriptions/{$subscriptionId}/cancel"
            && $request['effective_from'] === 'immediately');
    }

    #[DataProvider('liveStatuses')]
    public function test_live_subscription_is_cancelled_immediately_before_deletion(string $status): void
    {
        $user = $this->user(2);
        $this->subscription($user, 'sub_live', $status);
        Http::fake([
            self::API.'/customers*' => Http::response(['data' => []]),
            self::API.'/subscriptions/sub_live/cancel' => Http::response(['data' => ['status' => 'canceled']]),
        ]);

        $this->deleteAccount($user)->assertOk();

        $this->assertCancelled('sub_live');
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('subscriptions', ['paddle_id' => 'sub_live', 'status' => 'canceled']);
    }

    public static function liveStatuses(): array
    {
        return [['active'], ['past_due'], ['trialing'], ['paused']];
    }

    public function test_account_is_kept_when_paddle_refuses_to_cancel(): void
    {
        $user = $this->user(2);
        $this->subscription($user, 'sub_live');
        Http::fake([
            self::API.'/customers*' => Http::response(['data' => []]),
            self::API.'/subscriptions/sub_live/cancel' => Http::response([], 500),
            self::API.'/subscriptions/sub_live' => Http::response(['data' => ['status' => 'active']]),
        ]);

        $this->deleteAccount($user)->assertStatus(502);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('subscriptions', ['paddle_id' => 'sub_live', 'status' => 'active']);
        $this->assertSame('123456', Cache::get("delete_account_{$user->id}"), 'The code must stay usable for a retry.');
    }

    public function test_already_cancelled_in_paddle_does_not_block_deletion(): void
    {
        $user = $this->user(2);
        $this->subscription($user, 'sub_stale');
        Http::fake([
            self::API.'/customers*' => Http::response(['data' => []]),
            self::API.'/subscriptions/sub_stale/cancel' => Http::response([], 400),
            self::API.'/subscriptions/sub_stale' => Http::response(['data' => ['status' => 'canceled']]),
        ]);

        $this->deleteAccount($user)->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_subscription_known_only_to_paddle_is_cancelled(): void
    {
        $user = $this->user();
        $other = $this->user();
        $this->customer($user, 'ctm_mine');
        Http::fake([
            self::API.'/subscriptions?*' => Http::response(['data' => [
                $this->remoteSubscription('sub_unsynced', $user->id),
                $this->remoteSubscription('sub_no_custom_data', null),
                $this->remoteSubscription('sub_someone_else', $other->id),
            ]]),
            self::API.'/subscriptions/*/cancel' => Http::response(['data' => ['status' => 'canceled']]),
        ]);

        $this->deleteAccount($user)->assertOk();

        $this->assertCancelled('sub_unsynced');
        $this->assertCancelled('sub_no_custom_data');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'sub_someone_else/cancel'));
    }

    public function test_subscription_found_by_email_needs_a_matching_user_id(): void
    {
        $user = $this->user();
        Http::fake([
            self::API.'/customers*' => Http::response(['data' => [['id' => 'ctm_by_email']]]),
            self::API.'/subscriptions?*' => Http::response(['data' => [
                $this->remoteSubscription('sub_mine', $user->id),
                $this->remoteSubscription('sub_unattributed', null),
            ]]),
            self::API.'/subscriptions/*/cancel' => Http::response(['data' => ['status' => 'canceled']]),
        ]);

        $this->deleteAccount($user)->assertOk();

        $this->assertCancelled('sub_mine');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'sub_unattributed/cancel'));
    }

    public function test_account_with_billing_history_is_kept_when_paddle_is_unreachable(): void
    {
        $user = $this->user();
        $this->customer($user, 'ctm_mine');
        Http::fake(fn () => Http::failedConnection());

        $this->deleteAccount($user)->assertStatus(502);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_account_that_never_paid_can_be_deleted_while_paddle_is_down(): void
    {
        $user = $this->user();
        Http::fake(fn () => Http::response([], 500));

        $this->deleteAccount($user)->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_placeholder_and_cancelled_records_are_not_sent_to_paddle(): void
    {
        $user = $this->user();
        $this->subscription($user, 'sub_mock_abc');
        $this->subscription($user, 'sub_old', 'canceled');
        Http::fake([self::API.'/customers*' => Http::response(['data' => []])]);

        $this->deleteAccount($user)->assertOk();

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/subscriptions'));
    }

    public function test_cancellation_webhook_for_a_deleted_account_is_accepted(): void
    {
        $user = $this->user(2);
        $this->subscription($user, 'sub_gone', 'canceled');
        $userId = $user->id;
        $user->delete();

        Subscription::syncFromPaddleData([
            'id' => 'sub_gone',
            'status' => 'canceled',
            'custom_data' => ['userId' => $userId],
            'items' => [],
        ]);

        $this->assertDatabaseHas('subscriptions', ['paddle_id' => 'sub_gone', 'status' => 'canceled']);
    }

    public function test_reading_billing_never_creates_subscription_records(): void
    {
        $user = $this->user(2);

        $this->actingAs($user)->getJson('/api/subscription/billing')
            ->assertOk()
            ->assertJsonPath('subscribed', true)
            ->assertJsonPath('plan_name', $user->plan->display_name);

        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('subscription_items', 0);
        $this->assertNull($user->fresh()->plan_expires_at);
    }
}
