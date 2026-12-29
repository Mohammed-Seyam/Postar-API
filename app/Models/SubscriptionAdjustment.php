<?php

namespace App\Models;

use App\Modules\Admin\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A complimentary plan given by an administrator. */
class SubscriptionAdjustment extends Model
{
    protected $guarded = [];

    protected $casts = [
        'plan_id' => 'integer',
        'previous_plan_id' => 'integer',
        'previous_plan_expires_at' => 'datetime',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'applied_at' => 'datetime',
        'ended_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /** Grants that give access right now. */
    public function scopeInForce(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    /** In force, or due to start later. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('ends_at', '>', now());
    }

    public function status(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->ends_at->isPast() => 'expired',
            $this->starts_at->isFuture() => 'pending',
            default => 'complimentary',
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
