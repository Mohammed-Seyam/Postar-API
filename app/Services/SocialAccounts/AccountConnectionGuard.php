<?php

namespace App\Services\SocialAccounts;

use App\Models\SocialAccount;
use App\Models\User;

/**
 * Decides whether a user may connect a given external account.
 *
 * Called by every platform's OAuth callback AFTER the external account id is
 * known, so reconnecting an account the user already has never needs a free
 * plan slot. Throws exceptions whose message is the frontend error code:
 *
 *  - "{platform}_already_linked": the account belongs to another Postar user
 *    (soft-deleted rows included).
 *  - "plan_limit_reached": a NEW account would exceed plan.max_social_accounts.
 *    The cap is the total across all platforms.
 */
class AccountConnectionGuard
{
    public function assertCanConnect(User $user, string $platform, string $platformUserId): void
    {
        // A sign-in with the platform may have been started before the restriction.
        if ($user->isRestricted()) {
            throw new AccountConnectionException('account_restricted');
        }

        $owners = SocialAccount::withTrashed()
            ->where('platform', $platform)
            ->where('platform_user_id', $platformUserId)
            ->pluck('user_id');

        if ($owners->contains(fn ($ownerId) => (string) $ownerId !== (string) $user->id)) {
            throw new AccountConnectionException("{$platform}_already_linked");
        }

        if ($owners->isNotEmpty()) {
            // The user already has this account (possibly soft-unlinked): reconnect.
            return;
        }

        if (! $this->hasFreeSlot($user)) {
            throw new AccountConnectionException('plan_limit_reached');
        }
    }

    /**
     * Connected (not soft-deleted) accounts count against the plan cap.
     */
    public function hasFreeSlot(User $user): bool
    {
        $limit = (int) ($user->plan?->max_social_accounts ?? 0);

        return $user->socialAccounts()->count() < $limit;
    }
}
