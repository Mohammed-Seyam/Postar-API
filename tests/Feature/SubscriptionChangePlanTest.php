<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SubscriptionChangePlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'paddle.sandbox' => true,
            'paddle.prices.creator_monthly' => 'pri_creator',
            'paddle.prices.pro_monthly' => 'pri_pro',
        ]);
    }

    private function activeSubscription(User $user, array $overrides = []): Subscription
    {
        return Subscription::create($overrides + [
            'user_id' => $user->id,
            'billable_id' => $user->id,
            'billable_type' => User::class,
            'type' => 'default',
            'paddle_id' => 'sub_test_123',
            'paddle_subscription_id' => 'sub_test_123',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addDays(30),
        ]);
    }

    public function test_free_user_is_sent_to_checkout()
    {
        $user = User::factory()->create(['plan_id' => 1]);

        $this->actingAs($user)->postJson('/api/subscription/change-plan', ['plan' => 'pro'])
            ->assertStatus(409)
            ->assertJsonPath('requires_checkout', true);
    }

    public function test_creator_upgrades_to_pro_in_place()
    {
        $user = User::factory()->create(['plan_id' => 2]);
        $this->activeSubscription($user);

        Http::fake([
            'https://sandbox-api.paddle.com/subscriptions/sub_test_123' => Http::response(['data' => ['id' => 'sub_test_123']], 200),
        ]);

        $this->actingAs($user)->postJson('/api/subscription/change-plan', ['plan' => 'pro'])
            ->assertStatus(200)
            ->assertJsonPath('plan', 'pro');

        Http::assertSent(fn (HttpRequest $req) => $req->method() === 'PATCH'
            && $req['items'][0]['price_id'] === 'pri_pro'
            && $req['proration_billing_mode'] === 'prorated_immediately');

        $this->assertSame(3, (int) $user->fresh()->plan_id);
    }

    public function test_same_plan_is_rejected()
    {
        $user = User::factory()->create(['plan_id' => 3]);
        $this->activeSubscription($user);

        $this->actingAs($user)->postJson('/api/subscription/change-plan', ['plan' => 'pro'])
            ->assertStatus(409);
    }

    public function test_pending_cancellation_must_be_reactivated_first()
    {
        $user = User::factory()->create(['plan_id' => 2]);
        $this->activeSubscription($user, ['cancel_at_period_end' => true]);

        $this->actingAs($user)->postJson('/api/subscription/change-plan', ['plan' => 'pro'])
            ->assertStatus(409)
            ->assertJsonPath('requires_reactivation', true);
    }

    public function test_paddle_failure_keeps_current_plan()
    {
        $user = User::factory()->create(['plan_id' => 2]);
        $this->activeSubscription($user);

        Http::fake([
            'https://sandbox-api.paddle.com/subscriptions/sub_test_123' => Http::response(['error' => 'bad'], 400),
        ]);

        $this->actingAs($user)->postJson('/api/subscription/change-plan', ['plan' => 'pro'])
            ->assertStatus(500);

        $this->assertSame(2, (int) $user->fresh()->plan_id);
    }
}
