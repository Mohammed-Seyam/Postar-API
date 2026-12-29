<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** For a lost authenticator. Also signs the administrator out everywhere. */
class ResetAdminMfa extends Command
{
    protected $signature = 'admin:reset-mfa {email}';

    protected $description = "Remove an administrator's two-factor setup and end their sessions";

    public function handle(AuditLogger $audit): int
    {
        $admin = Admin::where('email', Str::lower((string) $this->argument('email')))->first();
        if (! $admin) {
            $this->error('No administrator has that email.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($admin, $audit) {
            $admin->forceFill([
                'mfa_enabled' => false,
                'mfa_secret_encrypted' => null,
                'mfa_last_used_step' => null,
                'session_version' => $admin->session_version + 1,
            ])->save();
            $admin->recoveryCodes()->delete();
            $audit->record('admin.mfa_reset', target: $admin);
        });

        $this->info('Two-factor authentication removed. They set it up again at the next sign-in.');

        return self::SUCCESS;
    }
}
