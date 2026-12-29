<?php

namespace App\Modules\Admin\Authentication;

use App\Modules\Admin\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TotpService
{
    /** Codes from one 30-second step either side are accepted, for clock drift. */
    private const WINDOW = 1;

    public function __construct(private Google2FA $google2fa) {}

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(Admin $admin, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(config('admin.mfa_issuer'), $admin->email, $secret);
    }

    /** Returns the time step the code belongs to, or null when it is wrong or already used. */
    public function matchingStep(string $secret, string $code, int $lastUsedStep = 0): ?int
    {
        $step = $this->google2fa->verifyKeyNewer($secret, $code, $lastUsedStep, self::WINDOW);

        return is_int($step) ? $step : null;
    }

    /** Accepts each code once, even when two requests arrive together. */
    public function consume(Admin $admin, string $code): bool
    {
        $step = $this->matchingStep($admin->mfa_secret_encrypted, $code, (int) $admin->mfa_last_used_step);

        return $step !== null && Admin::whereKey($admin->id)
            ->where(fn ($q) => $q->whereNull('mfa_last_used_step')->orWhere('mfa_last_used_step', '<', $step))
            ->update(['mfa_last_used_step' => $step]) === 1;
    }

    /** @return list<string> the codes in clear text, shown to the administrator once */
    public function issueRecoveryCodes(Admin $admin): array
    {
        $codes = [];
        for ($i = 0; $i < config('admin.recovery_codes'); $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        $admin->recoveryCodes()->delete();
        foreach ($codes as $code) {
            $admin->recoveryCodes()->create(['code_hash' => $this->hashRecoveryCode($code)]);
        }

        return $codes;
    }

    public function consumeRecoveryCode(Admin $admin, string $code): bool
    {
        return DB::table('admin_mfa_recovery_codes')
            ->where('admin_id', $admin->id)
            ->where('code_hash', $this->hashRecoveryCode($code))
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]) === 1;
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash_hmac('sha256', Str::lower(trim($code)), (string) config('app.key'));
    }
}
