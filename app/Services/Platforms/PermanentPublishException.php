<?php

namespace App\Services\Platforms;

/**
 * Publishing can't succeed until the user changes something (e.g. picks another
 * privacy level), so SchedulePostJob fails the target without retrying. The
 * message is shown to the user as-is.
 */
class PermanentPublishException extends \RuntimeException {}
