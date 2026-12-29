<?php

namespace App\Modules\Admin\Audit;

use App\Modules\Admin\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only: the application can add rows but never change or remove them. */
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'admin_audit_logs';

    protected $guarded = [];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array'];

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Audit records cannot be changed or deleted.');
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
