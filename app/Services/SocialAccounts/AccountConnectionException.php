<?php

namespace App\Services\SocialAccounts;

/**
 * The message is a frontend error code (e.g. plan_limit_reached,
 * tiktok_already_linked) that the OAuth callback passes in ?error=.
 */
class AccountConnectionException extends \Exception {}
