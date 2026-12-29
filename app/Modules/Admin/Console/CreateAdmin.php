<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Authorization\Permissions;
use App\Modules\Admin\Models\Admin;
use App\Modules\Admin\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** The only way to create an administrator. There is no registration endpoint. */
class CreateAdmin extends Command
{
    protected $signature = 'admin:create {email} {--name=} {--role=super_admin}';

    protected $description = 'Create a Control Center administrator';

    public function handle(AuditLogger $audit): int
    {
        $role = (string) $this->option('role');
        if (! array_key_exists($role, Permissions::ROLES)) {
            $this->error('Unknown role. Use one of: '.implode(', ', array_keys(Permissions::ROLES)));

            return self::FAILURE;
        }

        $data = [
            'email' => Str::lower((string) $this->argument('email')),
            'name' => $this->option('name') ?: $this->ask('Name'),
            'password' => (string) $this->secret('Password (at least 12 characters)'),
            'password_confirmation' => (string) $this->secret('Repeat the password'),
        ];

        $validator = Validator::make($data, [
            'email' => 'required|email|unique:admins,email',
            'name' => 'required|string|max:255',
            'password' => 'required|string|min:12|confirmed',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($data, $role, $audit) {
            Permissions::sync();
            $admin = Admin::create($data);
            $admin->roles()->attach(Role::where('key', $role)->firstOrFail());
            $audit->record('admin.created', target: $admin, new: ['email' => $admin->email, 'role' => $role]);
        });

        $this->info('Administrator created. Two-factor setup happens at first sign-in: do it now.');

        return self::SUCCESS;
    }
}
