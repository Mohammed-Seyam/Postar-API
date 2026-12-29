<?php

namespace App\Modules\Admin\Authorization;

use Illuminate\Support\Facades\DB;

/**
 * The permission matrix. This file is the source of truth; sync() copies it into
 * the admin_roles / admin_permissions tables.
 */
class Permissions
{
    public const SUPER_ADMIN = 'super_admin';

    public const ROLES = [
        self::SUPER_ADMIN => 'Super Admin',
        'support' => 'Support',
        'billing' => 'Billing Admin',
        'moderator' => 'Moderator',
        'developer' => 'Developer',
    ];

    /** Permission => roles that hold it. Super Admin holds everything. */
    public const MATRIX = [
        'dashboard.view' => ['support', 'billing', 'moderator', 'developer'],
        'dashboard.revenue' => ['billing'],
        'users.view' => ['support', 'moderator'],
        'users.view_basic' => ['support', 'billing', 'moderator', 'developer'],
        'users.restrict' => ['moderator'],
        'subscriptions.view' => ['support', 'billing'],
        'subscriptions.grant' => ['billing'],
        'subscriptions.manage' => ['billing'],
        'payments.view' => ['billing'],
        'payments.reconcile' => ['billing'],
        'publishing.view' => ['support', 'developer'],
        'publishing.retry' => ['developer'],
        'monitoring.view' => ['developer'],
        'audit.view' => [],
        'admins.manage' => [],
        'settings.manage' => [],
    ];

    public static function sync(): void
    {
        DB::transaction(function () {
            $now = now();

            foreach (self::ROLES as $key => $name) {
                DB::table('admin_roles')->updateOrInsert(['key' => $key], ['name' => $name, 'updated_at' => $now]);
            }

            $roleIds = DB::table('admin_roles')->pluck('id', 'key');

            foreach (self::MATRIX as $permission => $roles) {
                DB::table('admin_permissions')->updateOrInsert(['key' => $permission], ['updated_at' => $now]);
                $permissionId = DB::table('admin_permissions')->where('key', $permission)->value('id');

                DB::table('admin_role_permissions')->where('admin_permission_id', $permissionId)->delete();
                DB::table('admin_role_permissions')->insert(array_map(
                    fn ($role) => ['admin_role_id' => $roleIds[$role], 'admin_permission_id' => $permissionId],
                    [self::SUPER_ADMIN, ...$roles],
                ));
            }
        });
    }
}
