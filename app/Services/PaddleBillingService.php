<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaddleBillingService
{
    /** Statuses in which Paddle can still charge the customer. */
    private const BILLABLE_STATUSES = ['active', 'past_due', 'trialing', 'paused'];

    /**
     * Cancel, immediately, every subscription that could still charge this user.
     * Looks at the local records and also asks Paddle, because a missed webhook
     * leaves a paid subscription with no local row.
     *
     * @throws PaddleBillingException when billing could not be stopped
     */
    public function cancelAllFor(User $user): void
    {
        $local = Subscription::where('user_id', $user->id)
            ->whereIn('status', self::BILLABLE_STATUSES)
            ->get()
            ->map(fn ($sub) => $sub->paddle_subscription_id ?: $sub->paddle_id)
            ->filter(fn ($id) => $this->isRealId($id, 'sub_'))
            ->all();

        $customerId = $user->customer?->paddle_id;
        $customerId = $this->isRealId($customerId, 'ctm_') ? $customerId : null;

        $hasBillingHistory = $local !== []
            || $customerId !== null
            || $user->plan_id > 1
            || $user->transactions()->exists();

        try {
            $remote = $this->billableAtPaddle($user, $customerId);
        } catch (PaddleBillingException $e) {
            // An account with no trace of ever paying must stay deletable.
            if ($hasBillingHistory) {
                throw $e;
            }

            Log::warning('Deleting an account without billing history; Paddle lookup failed.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            $remote = [];
        }

        foreach (array_unique([...$local, ...$remote]) as $subscriptionId) {
            $this->cancelNow($subscriptionId);

            Subscription::where('user_id', $user->id)
                ->where(fn ($q) => $q->where('paddle_id', $subscriptionId)
                    ->orWhere('paddle_subscription_id', $subscriptionId))
                ->update([
                    'status' => 'canceled',
                    'ends_at' => now(),
                    'cancel_at_period_end' => false,
                    'cancel_at' => null,
                ]);
        }
    }

    /**
     * Cancel one subscription. Returns when a scheduled cancellation takes effect.
     *
     * @throws PaddleBillingException
     */
    public function cancel(string $subscriptionId, string $effectiveFrom): ?string
    {
        if (! $this->isRealId($subscriptionId, 'sub_')) {
            throw new PaddleBillingException("{$subscriptionId} is not a Paddle subscription.");
        }

        $response = $this->send(fn (PendingRequest $http) => $http->post(
            $this->url("/subscriptions/{$subscriptionId}/cancel"),
            ['effective_from' => $effectiveFrom],
        ));

        if ($response->failed()) {
            throw new PaddleBillingException("Paddle did not cancel {$subscriptionId} (HTTP {$response->status()}).");
        }

        return $response->json('data.scheduled_change.effective_at');
    }

    /**
     * One record, as Paddle has it now.
     *
     * @return array<string, mixed>
     *
     * @throws PaddleBillingException
     */
    public function fetch(string $path): array
    {
        $data = $this->getData($path, []);

        if ($data === []) {
            throw new PaddleBillingException("Paddle returned nothing for {$path}.");
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     *
     * @throws PaddleBillingException
     */
    public function list(string $path, array $query): array
    {
        return $this->getData($path, $query);
    }

    /**
     * @return list<string>
     */
    private function billableAtPaddle(User $user, ?string $customerId): array
    {
        // A stored customer id belongs to this user. One found by email might
        // not, so its subscriptions must name this user in custom_data.
        $ownedCustomer = $customerId !== null;

        $customerIds = $ownedCustomer
            ? [$customerId]
            : collect($this->getData('/customers', ['email' => $user->email]))->pluck('id')->all();

        if ($customerIds === []) {
            return [];
        }

        $subscriptions = $this->getData('/subscriptions', [
            'customer_id' => implode(',', $customerIds),
            'status' => implode(',', self::BILLABLE_STATUSES),
        ]);

        return collect($subscriptions)
            ->filter(function (array $subscription) use ($user, $ownedCustomer) {
                $ownerId = $subscription['custom_data']['userId']
                    ?? $subscription['custom_data']['user_id']
                    ?? null;

                if ($ownerId === null) {
                    return $ownedCustomer;
                }

                // Someone else's account paid under this email: leave it alone.
                return (string) $ownerId === (string) $user->id;
            })
            ->pluck('id')
            ->values()
            ->all();
    }

    private function cancelNow(string $subscriptionId): void
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post(
            $this->url("/subscriptions/{$subscriptionId}/cancel"),
            ['effective_from' => 'immediately'],
        ));

        // 404: Paddle has no such subscription, so it cannot bill for it.
        if ($response->successful() || $response->notFound()) {
            return;
        }

        $current = $this->send(fn (PendingRequest $http) => $http->get(
            $this->url("/subscriptions/{$subscriptionId}"),
        ));

        if ($current->successful() && $current->json('data.status') === 'canceled') {
            return;
        }

        throw new PaddleBillingException(
            "Paddle did not cancel subscription {$subscriptionId} (HTTP {$response->status()})."
        );
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     */
    private function getData(string $path, array $query): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->url($path), $query));

        if ($response->failed()) {
            throw new PaddleBillingException("Paddle lookup {$path} failed (HTTP {$response->status()}).");
        }

        return $response->json('data') ?? [];
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     */
    private function send(callable $request): Response
    {
        try {
            return $request(Http::withToken((string) config('paddle.api_key'))->acceptJson()->timeout(10));
        } catch (ConnectionException $e) {
            throw new PaddleBillingException('Could not reach Paddle: '.$e->getMessage(), previous: $e);
        }
    }

    private function url(string $path): string
    {
        return (config('paddle.sandbox', true) ? 'https://sandbox-api.paddle.com' : 'https://api.paddle.com').$path;
    }

    /** Placeholder ids (sub_mock_, ctm_mock_) mean nothing to Paddle. */
    private function isRealId(?string $id, string $prefix): bool
    {
        return $id !== null && str_starts_with($id, $prefix) && ! str_starts_with($id, $prefix.'mock_');
    }
}
