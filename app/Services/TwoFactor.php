<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Two-factor authentication for Pete Panel users: a TOTP secret (encrypted with
 * APP_KEY) plus 8 one-time recovery codes (only their sha256 is stored).
 */
class TwoFactor
{
    public const ISSUER = 'Pete Panel';
    public const RECOVERY_CODES = 8;

    public static function secret(User $user): ?string
    {
        if (empty($user->two_factor_secret)) {
            return null;
        }
        try {
            return Crypt::decryptString($user->two_factor_secret);
        } catch (Throwable $e) {
            return null; // APP_KEY changed: the admin disables 2FA with user:two-factor-disable
        }
    }

    /** Turns 2FA on with a secret the user just proved (a valid code). Returns the recovery codes, shown once. */
    public static function enable(User $user, string $secret, int $step): array
    {
        $codes = self::newRecoveryCodes();

        $user->forceFill([
            'two_factor_secret'         => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => json_encode(array_map([self::class, 'hash'], $codes)),
            'two_factor_confirmed_at'   => now(),
            'two_factor_last_step'      => $step,
        ])->save();

        return $codes;
    }

    public static function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret'         => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_last_step'      => null,
        ])->save();
    }

    /** New recovery codes replace the old ones. */
    public static function regenerateRecoveryCodes(User $user): array
    {
        $codes = self::newRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => json_encode(array_map([self::class, 'hash'], $codes))])->save();

        return $codes;
    }

    public static function remainingRecoveryCodes(User $user): int
    {
        return count(json_decode((string) $user->two_factor_recovery_codes, true) ?: []);
    }

    /**
     * True when $input is a valid authenticator code (each code works once) or an
     * unused recovery code (then spent).
     */
    public static function check(User $user, string $input): bool
    {
        $input  = trim($input);
        $secret = self::secret($user);

        if ($secret !== null && preg_match('/^\d[\d\s]{4,}\d$/', $input)) {
            $step = Totp::verify($secret, $input, $user->two_factor_last_step !== null ? (int) $user->two_factor_last_step : null);
            if ($step !== null) {
                $user->forceFill(['two_factor_last_step' => $step])->save();
                return true;
            }
            return false;
        }

        return self::useRecoveryCode($user, $input);
    }

    private static function useRecoveryCode(User $user, string $input): bool
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $input));
        if (strlen($normalized) !== 10) {
            return false;
        }

        $hashes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
        $hash   = self::hash($normalized);
        foreach ($hashes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();
                return true;
            }
        }

        return false;
    }

    /** @return list<string> "abcde-fghij" */
    private static function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'; // no 0/o, 1/l/i
        $codes    = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }

        return $codes;
    }

    private static function hash(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]/i', '', $code)));
    }
}
