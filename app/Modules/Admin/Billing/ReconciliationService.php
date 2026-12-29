<?php

namespace App\Modules\Admin\Billing;

use App\Models\Subscription;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use App\Services\PaddleBillingException;
use App\Services\PaddleBillingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "I paid but I am still on Free." Asks Paddle what really happened and applies
 * it with the same code the webhooks use. Nothing the browser or a stored webhook
 * says is trusted. Running it twice changes nothing the second time.
 */
class ReconciliationService
{
    public function __construct(private PaddleBillingService $paddle, private AuditLogger $audit) {}

    /** @return array{outcome: string, detail: string} */
    public function reconcile(string $transactionId, Admin $admin, string $reason): array
    {
        $lock = Cache::lock('reconcile:'.$transactionId, 60);
        abort_unless($lock->get(), 409, 'This payment is already being reconciled.');

        try {
            $user = null;
            $before = null;

            try {
                [$transaction, $subscription, $user, $refusal] = $this->verify($transactionId);
                $before = $user?->plan_id;

                $result = $refusal
                    ? ['outcome' => 'refused', 'detail' => $refusal]
                    : $this->apply($transaction, $subscription, $user);
            } catch (PaddleBillingException $e) {
                report($e);
                $result = ['outcome' => 'provider_unavailable', 'detail' => 'Paddle could not be reached or did not know this transaction. Nothing was changed.'];
            }

            DB::transaction(function () use ($transactionId, $admin, $reason, $result, $user, $before) {
                $after = $user?->refresh()->plan_id;
                DB::table('payment_reconciliations')->insert([
                    'paddle_transaction_id' => $transactionId,
                    'user_id' => $user?->id,
                    'admin_id' => $admin->id,
                    'reason' => $reason,
                    'outcome' => $result['outcome'],
                    'detail' => mb_substr($result['detail'], 0, 500),
                    'plan_before' => $before,
                    'plan_after' => $after,
                    'created_at' => now(),
                ]);
                $this->audit->record('payment.reconciled', $admin, $user, $reason,
                    ['plan_id' => $before],
                    ['plan_id' => $after, 'transaction' => $transactionId, 'outcome' => $result['outcome']]);
            });

            return $result;
        } finally {
            $lock->release();
        }
    }

    /** @return array{array, ?array, ?User, ?string} transaction, subscription, user, reason to refuse */
    private function verify(string $transactionId): array
    {
        $transaction = $this->paddle->fetch("/transactions/{$transactionId}");

        $ownerId = $transaction['custom_data']['userId'] ?? $transaction['custom_data']['user_id'] ?? null;
        $user = $ownerId ? User::find($ownerId) : null;
        $refuse = fn (string $why) => [$transaction, null, $user, $why];

        if (! $user) {
            return $refuse('The transaction does not name an existing Postar user.');
        }
        if (! in_array($transaction['status'] ?? null, ['completed', 'paid'], true)) {
            return $refuse('Paddle reports this transaction as "'.($transaction['status'] ?? 'unknown').'", not paid.');
        }

        $priceId = $transaction['items'][0]['price']['id'] ?? null;
        if (! $priceId || ! in_array($priceId, array_filter(config('paddle.prices')), true)) {
            return $refuse('The price on this transaction is not one of Postar\'s plans.');
        }

        $total = $transaction['details']['totals']['total'] ?? null;
        if (! is_numeric($total) || $total < 0 || empty($transaction['currency_code'])) {
            return $refuse('The amount or currency is missing.');
        }

        foreach ($this->paddle->list('/adjustments', ['transaction_id' => $transactionId]) as $adjustment) {
            if (in_array($adjustment['action'] ?? null, ['refund', 'chargeback'], true)
                && ($adjustment['status'] ?? null) !== 'rejected') {
                return $refuse('This payment has a refund or chargeback.');
            }
        }

        $subscriptionId = $transaction['subscription_id'] ?? null;
        if (! $subscriptionId) {
            return $refuse('There is no subscription behind this transaction.');
        }

        $subscription = $this->paddle->fetch("/subscriptions/{$subscriptionId}");
        $subscriptionOwner = $subscription['custom_data']['userId'] ?? $subscription['custom_data']['user_id'] ?? $ownerId;

        if ((string) $subscriptionOwner !== (string) $user->id) {
            return $refuse('The subscription belongs to a different user.');
        }
        if (! in_array($subscription['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            return $refuse('The subscription is "'.($subscription['status'] ?? 'unknown').'", so it gives no access.');
        }

        // The webhook code reads the owner from here.
        $subscription['custom_data']['userId'] = $user->id;

        return [$transaction, $subscription, $user, null];
    }

    private function apply(array $transaction, array $subscription, User $user): array
    {
        return DB::transaction(function () use ($transaction, $subscription, $user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $recorded = DB::table('transactions')->where('paddle_id', $transaction['id'])->exists();
            $known = Subscription::where('paddle_subscription_id', $subscription['id'])
                ->whereIn('status', ['active', 'trialing', 'past_due'])->exists();
            $plan = Subscription::mapPaddlePlanId($subscription['items'][0]['price']['id'] ?? '');

            if ($recorded && $known && $user->plan_id >= $plan) {
                return ['outcome' => 'already_active', 'detail' => 'The payment and subscription were already recorded. Nothing changed.'];
            }

            // An existing payment record is left exactly as it was.
            if (! $recorded) {
                Subscription::syncTransactionFromPaddleData($transaction);
            }
            Subscription::syncFromPaddleData($subscription);

            return ['outcome' => 'activated', 'detail' => 'Verified with Paddle and applied.'];
        });
    }
}
