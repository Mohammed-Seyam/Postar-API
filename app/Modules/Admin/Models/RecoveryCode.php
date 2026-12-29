<?php

namespace App\Modules\Admin\Models;

use Illuminate\Database\Eloquent\Model;

class RecoveryCode extends Model
{
    protected $table = 'admin_mfa_recovery_codes';

    protected $fillable = ['code_hash', 'used_at'];

    protected $hidden = ['code_hash'];

    protected $casts = ['used_at' => 'datetime'];
}
