<?php

namespace App\Modules\Admin\Billing;

use App\Models\Plan;
use App\Models\SubscriptionAdjustment;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use App\Services\EntitlementService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class GrantService
{
    public function __construct(private AuditLogger $audit, private EntitlementService $entitlements) {}

    public function grant(User $user, Admin $admin, Plan $plan, CarbonInterface $start, int $days, string $reason, ?string $note, string $key): SubscriptionAdjustment
    {
        $grant = DB::transaction(function () use ($user, $admin, $plan, $start, $days, $reason, $note, $key) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($existing = SubscriptionAdjustment::where('idempotency_key', $key)->first()) {
                abort_unless($existing->user_id === $user->id, 409, 'This request key was already used.');

                return $existing;
            }

            abort_if($user->accountStatus() === 'banned', 422, 'This account is banned.');
            abort_if(SubscriptionAdjustment::open()->where('user_id', $user->id)->exists(), 409,
                'This user already has a complimentary plan. Extend or revoke it instead.');
            abort_if($this->entitlements->paidPlan($user) >= $plan->id, 422,
                'This user already pays for that plan or a higher one.');

            $grant = SubscriptionAdjustment::create([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'starts_at' => $start,
                'ends_at' => $start->copy()->addDays($days),
                'reason' => $reason,
                'note' => $note,
                'admin_id' => $admin->id,
                'previous_plan_id' => $user->plan_id ?: 1,
                'previous_plan_expires_at' => $user->plan_expires_at,
                'applied_at' => $start->isPast() ? now() : null,
                'idempotency_key' => $key,
            ]);
            $this->entitlements->recompute($user);
            $this->audit->record('subscription.granted', $admin, $user, $reason,
                ['plan_id' => $grant->previous_plan_id],
                ['plan_id' => $plan->id, 'starts_at' => $grant->starts_at->toIso8601String(), 'ends_at' => $grant->ends_at->toIso8601String()]);

            return $grant;
        });

        if ($grant->wasRecentlyCreated) {
            $this->notify($user, $plan, $grant);
        }

        return $grant;
    }

    public function extend(SubscriptionAdjustment $grant, Admin $admin, int $days, string $reason): void
    {
        DB::transaction(function () use ($grant, $admin, $days, $reason) {
            $grant = SubscriptionAdjustment::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            abort_if($grant->revoked_at || $grant->ends_at->isPast(), 409, 'This grant has already ended.');

            $old = $grant->ends_at->copy();
            $grant->update(['ends_at' => $old->copy()->addDays($days)]);
            $this->audit->record('subscription.extended', $admin, $grant->user, $reason,
                ['ends_at' => $old->toIso8601String()], ['ends_at' => $grant->ends_at->toIso8601String()]);
        });
    }

    public function revoke(SubscriptionAdjustment $grant, Admin $admin, string $reason): void
    {
        DB::transaction(function () use ($grant, $admin, $reason) {
            $user = User::whereKey($grant->user_id)->lockForUpdate()->firstOrFail();
            $grant = SubscriptionAdjustment::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            abort_if($grant->revoked_at || $grant->ends_at->isPast(), 409, 'This grant has already ended.');

            $grant->update(['revoked_at' => now(), 'ended_at' => now(), 'revoked_by' => $admin->id, 'revoke_reason' => $reason]);
            $this->entitlements->recompute($user, $grant);
            $this->audit->record('subscription.grant_revoked', $admin, $user, $reason,
                ['plan_id' => $grant->plan_id], ['plan_id' => $user->plan_id]);
        });
    }

    private function notify(User $user, Plan $plan, SubscriptionAdjustment $grant): void
    {
        try {
            Mail::raw(
                "مرحباً {$user->name}،\n\nتمت إضافة باقة {$plan->display_name} إلى حسابك في Postar مجاناً حتى "
                .$grant->ends_at->toDateString().".\n\nلن يتم تحصيل أي مبلغ مقابل ذلك.",
                fn ($message) => $message->to($user->email)->subject('باقة مجانية على Postar')
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
