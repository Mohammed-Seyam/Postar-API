<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Paddle\Billable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Billable, HasApiTokens, HasFactory, HasUuids, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'settings',
    ];

    // Billing-critical columns are intentionally excluded from mass assignment.
    // They must only be set via forceFill() in trusted server-side flows
    // (webhooks, Paddle sync, registration), never from request input.

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'plan_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_active_at' => 'datetime',
        ];
    }

    /** Billing code may lower plan_id; a complimentary plan in force keeps its floor. */
    protected static function booted(): void
    {
        static::updating(function (User $user) {
            if ($user->isDirty('plan_id')) {
                $granted = \App\Services\EntitlementService::grantedPlan($user->id);
                if ($granted > (int) $user->plan_id) {
                    $user->plan_id = $granted;
                }
            }
        });
    }

    public function plan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function socialAccounts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function posts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function restrictions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(UserRestriction::class);
    }

    /** True while a suspension or ban is in force. */
    public function isRestricted(): bool
    {
        return $this->restrictions()->active()->exists();
    }

    /** active | suspended | banned, derived from the restrictions. */
    public function accountStatus(): string
    {
        $types = $this->relationLoaded('restrictions')
            ? $this->restrictions->pluck('type')
            : $this->restrictions()->active()->pluck('type');

        if ($types->contains(UserRestriction::BAN)) {
            return 'banned';
        }

        return $types->isEmpty() ? 'active' : 'suspended';
    }
}
