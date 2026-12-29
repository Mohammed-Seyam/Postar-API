<?php

namespace App\Modules\Admin\Audit;

use App\Modules\Admin\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of audit records. It lets failures propagate, so an action
 * wrapped in the same transaction is rolled back if it cannot be audited.
 */
class AuditLogger
{
    private const SENSITIVE = '/password|secret|token|code|authorization|cookie/i';

    public function record(
        string $action,
        ?Admin $actor = null,
        ?Model $target = null,
        ?string $reason = null,
        ?array $old = null,
        ?array $new = null,
    ): AdminAuditLog {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AdminAuditLog::create([
            'admin_id' => $actor?->getKey(),
            'action' => $action,
            'target_type' => $target ? class_basename($target) : null,
            'target_id' => $target ? (string) $target->getKey() : null,
            'reason' => $reason,
            'old_values' => $old === null ? null : $this->redact($old),
            'new_values' => $new === null ? null : $this->redact($new),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 512) : null,
            'correlation_id' => $request?->attributes->get('correlation_id'),
        ]);
    }

    /** Failed sign-ins and similar, which have no authenticated actor. */
    public function securityEvent(string $event, ?Admin $admin = null, ?string $email = null): void
    {
        DB::table('admin_security_events')->insert([
            'event' => $event,
            'admin_id' => $admin?->getKey(),
            'email' => $email === null ? null : mb_substr($email, 0, 255),
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 512),
            'created_at' => now(),
        ]);
    }

    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
