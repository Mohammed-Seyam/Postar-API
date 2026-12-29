<?php

namespace App\Modules\Admin\Billing;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionAdjustment;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Authentication\StepUpVerifier;
use App\Services\EntitlementService;
use App\Services\PaddleBillingException;
use App\Services\PaddleBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Paid subscriptions (mirrored from Paddle) and complimentary grants. */
class SubscriptionController
{
    public function __construct(private StepUpVerifier $stepUp) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'source' => 'nullable|in:paddle,complimentary',
            'status' => 'nullable|string|max:30',
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        $status = $filters['status'] ?? null;
        $like = isset($filters['search']) ? '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%' : null;

        if (($filters['source'] ?? 'paddle') === 'complimentary') {
            $query = SubscriptionAdjustment::query()->with('user:id,name,email')->orderByDesc('id');
            match ($status) {
                'complimentary' => $query->inForce(),
                'pending' => $query->open()->where('starts_at', '>', now()),
                'expired' => $query->whereNull('revoked_at')->where('ends_at', '<=', now()),
                'revoked' => $query->whereNotNull('revoked_at'),
                default => null,
            };
            if ($like) {
                $query->whereHas('user', fn ($q) => $q->whereRaw("email LIKE ? ESCAPE '!'", [$like])->orWhereRaw("name LIKE ? ESCAPE '!'", [$like]));
            }

            $page = $query->paginate(25);
            $plans = Plan::pluck('display_name', 'id');
            $page->through(fn (SubscriptionAdjustment $grant) => $this->grantRow($grant, $plans[$grant->plan_id] ?? null));

            return response()->json($page);
        }

        $page = DB::table('subscriptions')
            ->leftJoin('users', 'users.id', '=', 'subscriptions.user_id')
            ->when($status, fn ($q) => $q->where('subscriptions.status', $status))
            ->when($like, fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw("users.email LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("users.name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("subscriptions.paddle_subscription_id LIKE ? ESCAPE '!'", [$like])))
            ->orderByDesc('subscriptions.id')
            ->paginate(25, ['subscriptions.id', 'subscriptions.user_id', 'users.name as user_name', 'users.email as user_email',
                'subscriptions.paddle_subscription_id', 'subscriptions.paddle_plan_id', 'subscriptions.status',
                'subscriptions.created_at', 'subscriptions.current_period_end', 'subscriptions.cancel_at', 'subscriptions.ends_at']);
        $page->through(fn ($row) => $this->paidRow($row));

        return response()->json($page);
    }

    public function show(Subscription $subscription): JsonResponse
    {
        $user = User::find($subscription->user_id);
        $paddleId = $subscription->paddle_subscription_id ?: $subscription->paddle_id;

        return response()->json([
            'subscription' => $this->paidRow((object) ($subscription->getAttributes() + ['user_name' => $user?->name, 'user_email' => $user?->email])),
            'payments' => DB::table('transactions')->where('paddle_subscription_id', $paddleId)->orderByDesc('billed_at')
                ->get(['id', 'paddle_id', 'status', 'total', 'currency', 'billed_at']),
            // Which events arrived, not their contents: payloads hold personal data.
            'events' => DB::table('webhook_logs')
                ->where(fn ($q) => $q->where('payload->data->id', $paddleId)->orWhere('payload->data->subscription_id', $paddleId))
                ->orderByDesc('id')->limit(50)->get(['event_type', 'received_at', 'processed_at']),
            'grants' => SubscriptionAdjustment::where('user_id', $subscription->user_id)->orderByDesc('id')->get()
                ->map(fn ($grant) => $this->grantRow($grant, Plan::find($grant->plan_id)?->display_name)),
        ]);
    }

    public function grant(Request $request, GrantService $grants): JsonResponse
    {
        $data = $this->confirmed($request, [
            'user_id' => 'required|uuid|exists:users,id',
            'plan_id' => 'required|integer|in:2,3',
            'days' => 'required|integer|min:1|max:730',
            'starts_at' => 'nullable|date|after_or_equal:today',
            'note' => 'nullable|string|max:1000',
            'idempotency_key' => 'required|uuid',
        ]);

        $grant = $grants->grant(
            User::findOrFail($data['user_id']), $request->user(), Plan::findOrFail($data['plan_id']),
            isset($data['starts_at']) ? Carbon::parse($data['starts_at'])->utc() : now(),
            (int) $data['days'], $data['reason'], $data['note'] ?? null, $data['idempotency_key'],
        );

        return response()->json($this->grantRow($grant, Plan::find($grant->plan_id)?->display_name), 201);
    }

    public function extend(Request $request, SubscriptionAdjustment $grant, GrantService $grants): JsonResponse
    {
        $data = $this->confirmed($request, ['days' => 'required|integer|min:1|max:730']);
        $grants->extend($grant, $request->user(), (int) $data['days'], $data['reason']);

        return response()->json(['message' => 'Extended.']);
    }

    public function revoke(Request $request, SubscriptionAdjustment $grant, GrantService $grants): JsonResponse
    {
        $data = $this->confirmed($request);
        $grants->revoke($grant, $request->user(), $data['reason']);

        return response()->json(['message' => 'Revoked.']);
    }

    /** Cancels a paid subscription at Paddle. */
    public function cancel(Request $request, Subscription $subscription, PaddleBillingService $paddle, AuditLogger $audit, EntitlementService $entitlements): JsonResponse
    {
        $data = $this->confirmed($request, ['mode' => 'required|in:immediately,period_end']);
        $paddleId = $subscription->paddle_subscription_id ?: $subscription->paddle_id;

        abort_if($subscription->status === 'canceled', 409, 'This subscription is already cancelled.');
        abort_if($data['mode'] === 'period_end' && $subscription->cancel_at_period_end, 409, 'It is already set to cancel.');

        $lock = Cache::lock('subscription-cancel:'.$subscription->id, 30);
        abort_unless($lock->get(), 409, 'A cancellation is already in progress.');

        try {
            try {
                $effectiveAt = $paddle->cancel($paddleId, $data['mode'] === 'immediately' ? 'immediately' : 'next_billing_period');
            } catch (PaddleBillingException $e) {
                report($e);
                $audit->record('subscription.cancel_failed', $request->user(), $subscription, $data['reason']);
                abort(502, 'Paddle did not accept the cancellation. Nothing was changed.');
            }

            DB::transaction(function () use ($request, $subscription, $data, $effectiveAt, $audit, $entitlements) {
                $old = $subscription->only(['status', 'cancel_at_period_end']);
                $subscription->update($data['mode'] === 'immediately'
                    ? ['status' => 'canceled', 'ends_at' => now(), 'cancel_at_period_end' => false, 'cancel_at' => null]
                    : ['cancel_at_period_end' => true, 'cancel_at' => $effectiveAt ?? $subscription->current_period_end]);

                $user = User::find($subscription->user_id);
                if ($user && $data['mode'] === 'immediately') {
                    $entitlements->recompute($user);
                }
                $audit->record('subscription.canceled', $request->user(), $subscription, $data['reason'],
                    $old, $subscription->only(['status', 'cancel_at_period_end']) + ['mode' => $data['mode']]);
            });
        } finally {
            $lock->release();
        }

        return response()->json(['message' => 'Cancelled.']);
    }

    private function confirmed(Request $request, array $rules = []): array
    {
        $data = $request->validate($rules + ['reason' => 'required|string|min:5|max:1000', 'code' => 'required|digits:6']);
        $this->stepUp->verify($request->user(), $data['code']);

        return $data;
    }

    private function grantRow(SubscriptionAdjustment $grant, ?string $plan): array
    {
        return [
            'id' => $grant->id,
            'source' => 'complimentary',
            'user_id' => $grant->user_id,
            'user_name' => $grant->user?->name,
            'user_email' => $grant->user?->email,
            'plan' => $plan,
            'status' => $grant->status(),
            'starts_at' => $grant->starts_at,
            'ends_at' => $grant->ends_at,
            'reason' => $grant->reason,
        ];
    }

    /** Query-builder dates carry no zone; browsers would read them as local time. */
    private function utc(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date, 'UTC')->toIso8601String();
    }

    private function paidRow(object $row): array
    {
        $planId = Subscription::mapPaddlePlanId((string) $row->paddle_plan_id);

        return [
            'id' => $row->id,
            'source' => 'paddle',
            'user_id' => $row->user_id,
            'user_name' => $row->user_name,
            'user_email' => $row->user_email,
            'paddle_subscription_id' => $row->paddle_subscription_id,
            'plan' => $planId > 1 ? Plan::find($planId)?->display_name : null,
            'status' => $row->status,
            'starts_at' => $this->utc($row->created_at),
            'ends_at' => $this->utc($row->ends_at ?? $row->cancel_at ?? $row->current_period_end),
            'cancels_at' => $this->utc($row->cancel_at),
        ];
    }
}
