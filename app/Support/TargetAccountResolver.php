<?php

namespace App\Support;

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Turns a post request into the social accounts it targets and the
 * platform_options for each target (docs/MULTI_ACCOUNT_PLAN.md §3.5).
 *
 *  - social_account_ids[] (current clients): used as-is. Ownership and
 *    "active" are already enforced by the FormRequest.
 *  - platforms[] (legacy clients): each platform maps to the user's single
 *    active account on it; none → "missing", several → "ambiguous_platform".
 */
class TargetAccountResolver
{
    /**
     * @return Collection<int, SocialAccount>
     *
     * @throws TargetResolutionException
     */
    public function resolve(User $user, ?array $accountIds, ?array $platforms): Collection
    {
        if (! empty($accountIds)) {
            return $user->socialAccounts()
                ->active()
                ->whereIn('id', array_unique(array_map('intval', $accountIds)))
                ->get()
                ->values();
        }

        $platforms = array_values(array_unique($platforms ?? []));
        $byPlatform = $user->socialAccounts()
            ->active()
            ->whereIn('platform', $platforms)
            ->get()
            ->groupBy('platform');

        $missing = array_values(array_filter($platforms, fn ($p) => ! $byPlatform->has($p)));
        if (! empty($missing)) {
            throw TargetResolutionException::missingPlatforms($missing);
        }

        $ambiguous = $byPlatform->filter(fn (Collection $accounts) => $accounts->count() > 1)->keys()->all();
        if (! empty($ambiguous)) {
            throw TargetResolutionException::ambiguousPlatforms($ambiguous);
        }

        return $byPlatform->map(fn (Collection $accounts) => $accounts->first())->values();
    }

    /**
     * platform_options for one target: the platform-wide defaults
     * ("{platform}_options") overlaid with this account's overrides
     * ("account_options.{id}"). Null when neither was sent.
     */
    public function optionsFor(SocialAccount $account, array $validated): ?array
    {
        $defaults = $validated["{$account->platform}_options"] ?? null;
        $override = $validated['account_options'][$account->id] ?? null;

        if ($defaults === null && $override === null) {
            return null;
        }

        $allowed = array_flip(PlatformOptionRules::fields($account->platform));

        return array_intersect_key(array_merge($defaults ?? [], $override ?? []), $allowed);
    }
}
