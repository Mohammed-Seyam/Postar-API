<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Writes social account failures (linking, reconnecting, token refresh) to
 * storage/logs/accounts.log. Never pass tokens or authorization codes in.
 */
class AccountLog
{
    public static function failure(string $platform, string $stage, \Throwable|string $reason, array $context = []): void
    {
        if ($reason instanceof \Throwable) {
            $context['exception'] = $reason::class;
            $context['at'] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $reason->getFile()).':'.$reason->getLine();

            // A QueryException message carries every bound value, tokens included.
            $reason = $reason instanceof QueryException && $reason->getPrevious()
                ? $reason->getPrevious()->getMessage()
                : $reason->getMessage();
        }

        // HTTP client errors can quote the request URL, secrets and all.
        $reason = preg_replace(
            '/\b(access_token|refresh_token|client_secret|code)=[^&\s"\']+/i',
            '$1=[redacted]',
            $reason
        );

        try {
            Log::channel('accounts')->error("{$platform} {$stage} failed: {$reason}", $context);
        } catch (\Throwable $e) {
            // Logging must never break the request that is already failing.
            report($e);
        }
    }
}
