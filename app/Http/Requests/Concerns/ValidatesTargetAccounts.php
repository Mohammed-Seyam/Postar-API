<?php

namespace App\Http\Requests\Concerns;

use App\Support\PlatformOptionRules;
use Illuminate\Validation\Rule;

/**
 * Shared target rules for StorePostRequest / UpdatePostRequest:
 *
 *  - social_account_ids[]: must be the current user's connected, active accounts.
 *  - account_options.{id}: per-account option overrides, validated against the
 *    rules of that account's platform; the id must also be in social_account_ids.
 *  - {platform}_options: platform-wide defaults.
 */
trait ValidatesTargetAccounts
{
    /**
     * @param  bool  $required  true for store (ids or legacy platforms[] needed)
     */
    protected function targetAccountRules(bool $required): array
    {
        $user = $this->user();

        $ownedActive = Rule::exists('social_accounts', 'id')
            ->where('user_id', $user?->id)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        $rules = [
            'social_account_ids' => ($required ? 'required_without:platforms|' : 'sometimes|').'array|min:1',
            'social_account_ids.*' => ['integer', 'distinct', $ownedActive],
            'account_options' => 'nullable|array',
        ] + PlatformOptionRules::platformDefaults();

        $optionIds = array_keys((array) $this->input('account_options', []));
        if (empty($optionIds) || ! $user) {
            return $rules;
        }

        $platforms = $user->socialAccounts()
            ->whereIn('id', array_filter($optionIds, 'is_numeric'))
            ->pluck('platform', 'id');

        foreach ($optionIds as $id) {
            $key = "account_options.{$id}";
            $platform = $platforms[$id] ?? null;

            if ($platform === null) {
                // Not one of the user's accounts: reject the key outright.
                $rules[$key] = 'prohibited';

                continue;
            }

            $rules += PlatformOptionRules::forKey($platform, $key);
            $rules[$key] = ['nullable', 'array', function ($attribute, $value, $fail) use ($id) {
                $ids = array_map('intval', (array) $this->input('social_account_ids', []));
                if (! in_array((int) $id, $ids, true)) {
                    $fail('account_options keys must also be listed in social_account_ids.');
                }
            }];
        }

        return $rules;
    }
}
