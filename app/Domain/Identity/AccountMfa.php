<?php

namespace App\Domain\Identity;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Notifications\EssentialNotices;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

final class AccountMfa
{
    public function __construct(private readonly Google2FA $otp, private readonly AuditRecorder $audit) {}

    public function newSecret(): string
    {
        return $this->otp->generateSecretKey(32);
    }

    public function uri(User $account, #[\SensitiveParameter] string $secret): string
    {
        return $this->otp->getQRCodeUrl('UniPass', $account->email, $secret);
    }

    /** @return list<string> */
    public function enable(int $id, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, string $credentialFingerprint): array
    {
        return DB::transaction(function () use ($id, $secret, $code, $credentialFingerprint) {
            $account = User::query()->lockForUpdate()->findOrFail($id);
            abort_if($account->mfa_enabled_at !== null, 409, __('Two-step verification is already enabled.'));
            abort_unless(hash_equals($credentialFingerprint, self::credentialFingerprint($account)), 409, __('Start two-step setup again.'));
            $step = $this->step($secret, $code, 0);
            if ($step === null) {
                throw ValidationException::withMessages(['code' => __('Enter a valid current authenticator code.')]);
            }
            $recovery = array_map(fn () => bin2hex(random_bytes(12)), range(1, 8));
            $account->forceFill([
                'mfa_secret' => $secret,
                'mfa_recovery_hashes' => array_map(fn (string $code) => hash('sha256', $code), $recovery),
                'mfa_last_step' => $step,
                'mfa_enabled_at' => now(),
            ])->save();
            app(EssentialNotices::class)->security($id, 'mfa-enabled:'.(string) Str::uuid(), 'Two-step verification enabled',
                'Two-step verification was enabled. If you did not make this change, contact university support.');
            $this->audit->record('account.mfa.enabled', User::class, $id);

            return $recovery;
        }, 3);
    }

    public static function credentialFingerprint(User $account): string
    {
        return hash('sha256', $account->getAuthPassword());
    }

    private function step(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $last): ?int
    {
        if (! preg_match('/^\d{6}$/D', $code)) {
            return null;
        }
        $step = $this->otp->verifyKeyNewer($secret, $code, $last, 1, intdiv(now()->getTimestamp(), 30));

        return is_int($step) ? $step : null;
    }

    public function authenticate(int $id, string $fingerprint, #[\SensitiveParameter] string $code): ?User
    {
        return DB::transaction(function () use ($id, $fingerprint, $code) {
            $account = User::query()->lockForUpdate()->find($id);
            if (! $account || ! $account->mfa_enabled_at || ! $account->mfa_secret ||
                ! hash_equals($fingerprint, self::credentialFingerprint($account))) {
                return null;
            }
            $step = $this->step($account->mfa_secret, $code, (int) $account->mfa_last_step);
            if ($step !== null) {
                $account->forceFill(['mfa_last_step' => $step])->save();

                return $account;
            }
            if (! preg_match('/^[a-fA-F0-9]{24}$/D', $code)) {
                return null;
            }
            $recoveryHash = hash('sha256', strtolower($code));
            $stored = $account->getAttributeValue('mfa_recovery_hashes');
            if (! is_array($stored)) {
                return null;
            }
            foreach ($stored as $index => $hash) {
                if (is_string($hash) && hash_equals($hash, $recoveryHash)) {
                    unset($stored[$index]);
                    $account->forceFill(['mfa_recovery_hashes' => array_values($stored)])->save();
                    $this->audit->record('account.mfa.recovery_used', User::class, $id);

                    return $account;
                }
            }

            return null;
        }, 3);
    }
}
