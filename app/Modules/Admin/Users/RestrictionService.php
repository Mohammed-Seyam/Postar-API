<?php

namespace App\Modules\Admin\Users;

use App\Models\User;
use App\Models\UserRestriction;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class RestrictionService
{
    public function __construct(private AuditLogger $audit) {}

    public function restrict(User $user, Admin $admin, string $type, string $reason, ?CarbonInterface $expiresAt = null): void
    {
        DB::transaction(function () use ($user, $admin, $type, $reason, $expiresAt) {
            // Serialises concurrent actions on the same account.
            User::whereKey($user->id)->lockForUpdate()->first();
            $current = $user->restrictions()->active()->get();
            $before = $user->accountStatus();

            abort_if($current->contains('type', UserRestriction::BAN), 409, 'This account is already banned.');
            abort_if(
                $type === UserRestriction::SUSPENSION && $current->isNotEmpty(),
                409, 'This account is already suspended.'
            );

            // A ban replaces a running suspension.
            foreach ($current as $restriction) {
                $restriction->update(['revoked_at' => now(), 'revoked_by' => $admin->id, 'revoke_reason' => 'Replaced by a ban.']);
            }

            $user->restrictions()->create([
                'type' => $type,
                'reason' => $reason,
                'admin_id' => $admin->id,
                'starts_at' => now(),
                'expires_at' => $expiresAt,
            ]);
            $user->tokens()->delete();

            $this->audit->record(
                $type === UserRestriction::BAN ? 'user.banned' : 'user.suspended',
                $admin, $user, $reason,
                ['status' => $before],
                ['status' => $user->accountStatus(), 'expires_at' => $expiresAt?->toIso8601String()],
            );
        });
    }

    public function lift(User $user, Admin $admin, string $type, string $reason): void
    {
        DB::transaction(function () use ($user, $admin, $type, $reason) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $current = $user->restrictions()->active()->where('type', $type)->get();
            abort_if($current->isEmpty(), 409, $type === UserRestriction::BAN ? 'This account is not banned.' : 'This account is not suspended.');
            $before = $user->accountStatus();

            foreach ($current as $restriction) {
                $restriction->update(['revoked_at' => now(), 'revoked_by' => $admin->id, 'revoke_reason' => $reason]);
            }

            $this->audit->record(
                $type === UserRestriction::BAN ? 'user.unbanned' : 'user.reactivated',
                $admin, $user, $reason,
                ['status' => $before],
                ['status' => $user->accountStatus()],
            );
        });
    }
}
