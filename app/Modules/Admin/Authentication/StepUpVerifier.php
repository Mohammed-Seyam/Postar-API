<?php

namespace App\Modules\Admin\Authentication;

use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** A fresh authenticator code for critical actions, so an unattended session is not enough. */
class StepUpVerifier
{
    public function __construct(private TotpService $totp, private AuditLogger $audit) {}

    public function verify(Admin $admin, string $code): void
    {
        $key = 'admin-mfa:'.$admin->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->audit->securityEvent('step_up_throttled', $admin, $admin->email);
            abort(429, 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
        }

        if (! $this->totp->consume($admin, $code)) {
            RateLimiter::hit($key, 900);
            $this->audit->securityEvent('step_up_failed', $admin, $admin->email);

            throw ValidationException::withMessages([
                'code' => 'That code is not valid. Each code works once, so wait for the next one.',
            ]);
        }

        RateLimiter::clear($key);
    }
}
