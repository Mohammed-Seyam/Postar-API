<?php

namespace App\Modules\Admin\Models;

use App\Modules\Admin\Authorization\Permissions;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

class Admin extends Authenticatable
{
    protected $table = 'admins';

    // Activation, MFA and session fields are set with forceFill() only.
    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'mfa_secret_encrypted', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'mfa_secret_encrypted' => 'encrypted',
        'is_active' => 'boolean',
        'mfa_enabled' => 'boolean',
        'last_login_at' => 'datetime',
    ];

    // There is no remember_token column: admin sessions are never "remembered".
    public function getRememberTokenName()
    {
        return '';
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'admin_user_roles', 'admin_id', 'admin_role_id');
    }

    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(RecoveryCode::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->roles()->where('key', Permissions::SUPER_ADMIN)->exists();
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        if ($this->isSuperAdmin()) {
            return array_keys(Permissions::MATRIX);
        }

        return DB::table('admin_user_roles')
            ->join('admin_role_permissions', 'admin_role_permissions.admin_role_id', '=', 'admin_user_roles.admin_role_id')
            ->join('admin_permissions', 'admin_permissions.id', '=', 'admin_role_permissions.admin_permission_id')
            ->where('admin_user_roles.admin_id', $this->id)
            ->distinct()
            ->pluck('admin_permissions.key')
            ->all();
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissionKeys(), true);
    }
}
