<?php

namespace App\Support;

/**
 * TikTok's Direct Post rules for one target's final options (platform defaults
 * overlaid with the account's overrides). Checked when the post is created or
 * updated, and again right before publishing.
 *
 * Messages are bilingual: they are shown in the Arabic UI and to TikTok's reviewers.
 */
class TikTokOptionRules
{
    /**
     * @return array<string, string> option name → message; empty when valid
     */
    public static function errors(?array $options): array
    {
        $options ??= [];
        $errors = [];

        $yourBrand = (bool) ($options['brand_organic_toggle'] ?? false);
        $brandedContent = (bool) ($options['brand_content_toggle'] ?? false);

        if (empty($options['privacy_level'])) {
            $errors['privacy_level'] = 'يرجى اختيار من يمكنه مشاهدة هذا المنشور على TikTok. (Select who can view this post on TikTok.)';
        } elseif ($brandedContent && $options['privacy_level'] === 'SELF_ONLY') {
            $errors['privacy_level'] = 'لا يمكن أن يكون المحتوى ذو العلامة التجارية خاصاً. (Branded content visibility cannot be set to private.)';
        }

        if (($options['commercial_content_toggle'] ?? false) && ! $yourBrand && ! $brandedContent) {
            $errors['commercial_content_toggle'] = 'يجب الإشارة إلى ما إذا كان المحتوى يروّج لنفسك أو لطرف ثالث أو لكليهما. (You need to indicate if your content promotes yourself, a third party, or both.)';
        }

        return $errors;
    }
}
