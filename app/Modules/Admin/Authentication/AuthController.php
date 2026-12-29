<?php

namespace App\Modules\Admin\Authentication;

use App\Modules\Admin\Audit\AdminAuditLog;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Admin\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController
{
    private const DECAY_SECONDS = 900;

    public function __construct(private TotpService $totp, private AuditLogger $audit) {}

    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    /** Step one: the password. It never signs anyone in by itself. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
        ]);

        $email = Str::lower($data['email']);
        // Email and address together, so a stranger cannot lock the owner out.
        $pairKey = 'admin-login:'.sha1($email.'|'.$request->ip());
        $ipKey = 'admin-login-ip:'.$request->ip();
        $this->ensureNotThrottled([$pairKey => 5, $ipKey => 20], null, $email);

        $admin = Admin::where('email', $email)->first();
        // Hash even for unknown emails so response time does not reveal them.
        $passwordOk = Hash::check($data['password'], $admin?->password ?? $this->dummyHash());

        if (! $admin || ! $passwordOk || ! $admin->is_active) {
            RateLimiter::hit($pairKey, self::DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);
            $this->audit->securityEvent(
                $admin && $passwordOk ? 'login_disabled_account' : 'login_failed', $admin, $email
            );

            return response()->json(['message' => 'These credentials do not match our records.'], 422);
        }

        RateLimiter::clear($pairKey);

        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('admin.pending', [
            'id' => $admin->id,
            'version' => $admin->session_version,
            'expires' => now()->addMinutes(config('admin.mfa_pending_minutes'))->getTimestamp(),
        ]);

        return response()->json([
            'mfa_required' => true,
            'mfa_enrolled' => $admin->mfa_enabled,
            'csrf_token' => $request->session()->token(),
        ]);
    }

    public function mfaSetup(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin($request);
        abort_if($admin->mfa_enabled, 409, 'Two-factor authentication is already set up.');

        $secret = $this->totp->newSecret();
        $request->session()->put('admin.enrolment_secret', Crypt::encryptString($secret));

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => $this->totp->otpauthUrl($admin, $secret),
        ]);
    }

    public function mfaConfirm(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin($request);
        abort_if($admin->mfa_enabled, 409, 'Two-factor authentication is already set up.');

        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $encrypted = $request->session()->get('admin.enrolment_secret');
        abort_if(! $encrypted, 409, 'Start the setup again.');

        $this->ensureMfaNotThrottled($admin);
        $secret = Crypt::decryptString($encrypted);
        $step = $this->totp->matchingStep($secret, $code);

        if ($step === null) {
            return $this->wrongCode($admin);
        }

        $codes = DB::transaction(function () use ($admin, $secret, $step) {
            $admin->forceFill([
                'mfa_secret_encrypted' => $secret,
                'mfa_enabled' => true,
                'mfa_last_used_step' => $step,
            ])->save();
            $this->audit->record('admin.mfa_enrolled', $admin, $admin);

            return $this->totp->issueRecoveryCodes($admin);
        });

        return $this->completeLogin($request, $admin, ['recovery_codes' => $codes]);
    }

    public function mfaVerify(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin($request);
        abort_unless($admin->mfa_enabled, 409, 'Two-factor authentication is not set up yet.');
        $code = $request->validate(['code' => 'required|digits:6'])['code'];
        $this->ensureMfaNotThrottled($admin);

        return $this->totp->consume($admin, $code)
            ? $this->completeLogin($request, $admin)
            : $this->wrongCode($admin);
    }

    public function mfaRecovery(Request $request): JsonResponse
    {
        $admin = $this->pendingAdmin($request);
        abort_unless($admin->mfa_enabled, 409, 'Two-factor authentication is not set up yet.');
        $code = $request->validate(['code' => 'required|string|max:32'])['code'];
        $this->ensureMfaNotThrottled($admin);

        if (! $this->totp->consumeRecoveryCode($admin, $code)) {
            return $this->wrongCode($admin);
        }

        $this->audit->record('admin.recovery_code_used', $admin, $admin);

        return $this->completeLogin($request, $admin);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request, $request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->audit->record('admin.logout', $request->user(), $request->user());
        $this->endSession($request);

        return response()->json(['message' => 'Signed out.', 'csrf_token' => $request->session()->token()]);
    }

    /** Signs this administrator out everywhere, including here. */
    public function revokeSessions(Request $request): JsonResponse
    {
        $admin = $request->user();

        DB::transaction(function () use ($admin) {
            $admin->increment('session_version');
            $this->audit->record('admin.sessions_revoked', $admin, $admin);
        });
        $this->endSession($request);

        return response()->json(['message' => 'All sessions revoked.', 'csrf_token' => $request->session()->token()]);
    }

    private function completeLogin(Request $request, Admin $admin, array $extra = []): JsonResponse
    {
        RateLimiter::clear($this->mfaKey($admin));
        $newDevice = ! AdminAuditLog::where('admin_id', $admin->id)
            ->where('action', 'admin.login')
            ->where('ip_address', $request->ip())
            ->where('user_agent', mb_substr((string) $request->userAgent(), 0, 512))
            ->exists();

        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->forget(['admin.pending', 'admin.enrolment_secret']);
        $request->session()->put([
            'admin.version' => $admin->session_version,
            'admin.signed_in_at' => now()->getTimestamp(),
            'admin.seen_at' => now()->getTimestamp(),
        ]);

        $admin->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('admin.login', $admin, $admin);

        if ($newDevice) {
            $this->sendNewDeviceAlert($request, $admin);
        }

        return response()->json($this->profile($request, $admin) + $extra);
    }

    private function profile(Request $request, Admin $admin): array
    {
        return [
            'admin' => $admin->only(['id', 'name', 'email', 'last_login_at']),
            'roles' => $admin->roles()->pluck('key'),
            'permissions' => $admin->permissionKeys(),
            'csrf_token' => $request->session()->token(),
        ];
    }

    private function endSession(Request $request): void
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function pendingAdmin(Request $request): Admin
    {
        $pending = $request->session()->get('admin.pending');
        $admin = $pending && $pending['expires'] >= now()->getTimestamp() ? Admin::find($pending['id']) : null;

        abort_if(
            ! $admin || ! $admin->is_active || $admin->session_version !== $pending['version'],
            401, 'Sign in again.'
        );

        return $admin;
    }

    private function mfaKey(Admin $admin): string
    {
        return 'admin-mfa:'.$admin->id;
    }

    private function ensureMfaNotThrottled(Admin $admin): void
    {
        $this->ensureNotThrottled([$this->mfaKey($admin) => 5], $admin, $admin->email);
    }

    private function wrongCode(Admin $admin): JsonResponse
    {
        RateLimiter::hit($this->mfaKey($admin), self::DECAY_SECONDS);
        $this->audit->securityEvent('mfa_failed', $admin, $admin->email);

        return response()->json(['message' => 'That code is not valid.'], 422);
    }

    /** @param array<string, int> $limits */
    private function ensureNotThrottled(array $limits, ?Admin $admin, string $email): void
    {
        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $this->audit->securityEvent('login_throttled', $admin, $email);
                abort(429, 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
            }
        }
    }

    private function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make(Str::random(32));
    }

    private function sendNewDeviceAlert(Request $request, Admin $admin): void
    {
        try {
            Mail::raw(
                "A sign-in to the Postar Control Center from a new device or address.\n\n"
                .'Time: '.now()->toDayDateTimeString()."\nIP: ".$request->ip()."\nDevice: ".$request->userAgent()
                ."\n\nIf this was not you, run: php artisan admin:reset-mfa {$admin->email} and change the password.",
                fn ($message) => $message->to($admin->email)->subject('New Control Center sign-in')
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
