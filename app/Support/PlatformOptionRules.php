<?php

namespace App\Support;

/**
 * Validation rules for the per-platform publishing options stored in
 * post_targets.platform_options. Shared by StorePostRequest/UpdatePostRequest
 * for both the platform-wide defaults ("tiktok_options") and the per-account
 * overrides ("account_options.{id}").
 */
class PlatformOptionRules
{
    private const RULES = [
        'youtube' => [
            'privacy' => 'nullable|string|in:public,unlisted,private',
            'category' => 'nullable|string',
            'keywords' => 'nullable|string',
            'madeForKids' => 'nullable|boolean',
        ],
        'tiktok' => [
            'privacy_level' => 'nullable|string|in:PUBLIC_TO_EVERYONE,MUTUAL_FOLLOW_FRIENDS,FOLLOWER_OF_CREATOR,SELF_ONLY',
            'disable_comment' => 'nullable|boolean',
            'disable_duet' => 'nullable|boolean',
            'disable_stitch' => 'nullable|boolean',
            'video_cover_timestamp_ms' => 'nullable|integer|min:0',
            'photo_cover_index' => 'nullable|integer|min:0',
            'auto_add_music' => 'nullable|boolean',
            // Commercial content disclosure (read by TikTokPublishService).
            'commercial_content_toggle' => 'nullable|boolean',
            'brand_organic_toggle' => 'nullable|boolean',
            'brand_content_toggle' => 'nullable|boolean',
        ],
        'instagram' => [
            'share_to_feed' => 'nullable|boolean',
        ],
    ];

    /**
     * Rules for one platform's option object under the given key,
     * e.g. forKey('tiktok', 'account_options.15').
     */
    public static function forKey(string $platform, string $key): array
    {
        $rules = [$key => 'nullable|array'];

        foreach (self::RULES[$platform] ?? [] as $field => $rule) {
            $rules["{$key}.{$field}"] = $rule;
        }

        return $rules;
    }

    /**
     * Rules for the platform-wide defaults: youtube_options, tiktok_options, …
     */
    public static function platformDefaults(): array
    {
        $rules = [];
        foreach (array_keys(self::RULES) as $platform) {
            $rules += self::forKey($platform, "{$platform}_options");
        }

        return $rules;
    }

    /**
     * Only the option keys known for the platform (drops anything unvalidated).
     */
    public static function fields(string $platform): array
    {
        return array_keys(self::RULES[$platform] ?? []);
    }
}
