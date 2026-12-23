<?php

namespace App\Services\Platforms;

use Carbon\CarbonInterface;

/**
 * The platform can't accept this post until a known later time (a quota, not an
 * error). SchedulePostJob keeps the target pending and stores the time in
 * post_targets.deferred_until; postar:publish-scheduled picks it up again then.
 */
class PublishDeferredException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly CarbonInterface $retryAt,
        string $message,
    ) {
        parent::__construct($message);
    }
}
