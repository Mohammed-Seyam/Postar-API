<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\SubscriptionAdjustment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * users.plan_id is what a user may do: the higher of what they pay for and what
 * they were given. Billing code keeps writing it directly; User::saving() raises
 * the value if a grant is in force. This class handles the other direction: what
 * the plan falls back to when a grant starts or ends.
 */
class EntitlementService
{
    /** Statuses in which a paid subscription still gives access. */
    private const PAID_STATUSES = ['active', 'trialing', 'past_due', 'paused'];

    public static function grantedPlan(string $userId): int
    {
        return (int) SubscriptionAdjustment::inForce()->where('user_id', $userId)->max('plan_id');
    }

    /** @param SubscriptionAdjustment|null $ended the grant that just stopped applying */
    public function recompute(User $user, ?SubscriptionAdjustment $ended = null): void
    {
        $paid = $this->paidPlan($user, $ended);

        $user->forceFill(['plan_id' => max($paid, self::grantedPlan($user->id), 1)])->save();
        Cache::forget('plan_context:'.$user->id);
    }

    public function paidPlan(User $user, ?SubscriptionAdjustment $ended = null): int
    {
        $subscriptions = Subscription::where('user_id', $user->id)->get();

        if ($subscriptions->isNotEmpty()) {
            return (int) $subscriptions->whereIn('status', self::PAID_STATUSES)
                ->map(fn ($sub) => Subscription::mapPaddlePlanId((string) $sub->paddle_plan_id))
                ->max() ?: 1;
        }

        // No subscription record at all: go back to what they had before the grant.
        if (! $ended) {
            return (int) $user->plan_id;
        }

        $expired = $ended->previous_plan_expires_at?->isPast() ?? false;

        return $expired ? 1 : $ended->previous_plan_id;
    }
}
