<?php

namespace App\Services\Platforms;

/**
 * An error returned by TikTok's API, keeping TikTok's own error code.
 */
class TikTokApiException extends \RuntimeException
{
    public const CANNOT_POST_MESSAGE = 'لا يمكن لهذا الحساب النشر على TikTok حالياً. يرجى المحاولة لاحقاً. (This account cannot post to TikTok right now. Please try again later.)';

    /** creator_info codes meaning "this creator can't post right now". */
    private const CANNOT_POST_CODES = [
        'spam_risk_too_many_posts',
        'spam_risk_user_banned_from_posting',
        'reached_active_user_cap',
    ];

    public function __construct(string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    public function creatorCannotPost(): bool
    {
        return in_array($this->errorCode, self::CANNOT_POST_CODES, true);
    }
}
