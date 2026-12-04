<?php

namespace App\Services;

use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Two-factor authentication for Pete Panel users. Optional, per user, two methods:
 *  - "totp": a 6-digit code from an authenticator app (secret encrypted with APP_KEY);
 *  - "email": a 6-digit code emailed at each sign-in through the Notifications SMTP
 *    server (SendGrid), valid 10 minutes, once.
 * Both come with 8 one-time recovery codes (only their sha256 is stored), for a lost
 * phone or an SMTP server that stopped sending.
 */
class TwoFactor
{
    public const ISSUER = 'Pete Panel';
    public const RECOVERY_CODES = 8;

    public const METHOD_TOTP  = 'totp';
    public const METHOD_EMAIL = 'email';

    public const EMAIL_CODE_MINUTES = 10;
    public const EMAIL_CODE_TRIES   = 5;
    public const EMAIL_RESEND_SECONDS = 60;

    /** What each emailed code is for (it only works for that). */
    public const PURPOSES = [
        'login'  => 'sign in',
        'setup'  => 'turn on two-factor authentication',
        'manage' => 'turn off two-factor authentication',
    ];

    public static function method(User $user): string
    {
        return $user->two_factor_method === self::METHOD_EMAIL ? self::METHOD_EMAIL : self::METHOD_TOTP;
    }

    /** Email codes can be sent: the Notifications page has the SMTP server. */
    public static function emailAvailable(): bool
    {
        return AdminNotifier::smtpReady();
    }

    /** "pedro@gmail.com" → "p••••o@gmail.com" */
    public static function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $shown = mb_strlen($name) <= 2 ? mb_substr($name, 0, 1) . '•' : mb_substr($name, 0, 1) . str_repeat('•', min(6, mb_strlen($name) - 2)) . mb_substr($name, -1);

        return $shown . '@' . $domain;
    }

    /**
     * Emails a new 6-digit code to the user for $purpose and remembers its hash in the
     * session. Returns null when sent, else the reason it was not.
     */
    public static function sendEmailCode(User $user, string $purpose, string $ip): ?string
    {
        $key  = self::emailKey($purpose);
        $prev = session($key);
        if (is_array($prev) && ($prev['sent_at'] ?? 0) > time() - self::EMAIL_RESEND_SECONDS) {
            return 'A code was sent less than a minute ago. Check the inbox (and spam) or wait a minute.';
        }
        if (! self::emailAvailable()) {
            return 'Email is not set up in Notifications (SMTP server), so no code can be sent.';
        }

        $code     = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $settings = AdminNotifier::settings();
        $error    = AdminNotifier::sendMailable([$user->email], new LoginCodeMail(
            $code,
            self::EMAIL_CODE_MINUTES,
            self::PURPOSES[$purpose] ?? 'sign in',
            $ip,
            AdminNotifier::serverLabel($settings),
            (string) $settings['from_address'],
            (string) $settings['from_name']
        ), $settings);

        if ($error !== null) {
            return 'The code email could not be sent: ' . $error;
        }

        session([$key => [
            'hash'    => hash('sha256', $code),
            'user'    => $user->id,
            'expires' => time() + self::EMAIL_CODE_MINUTES * 60,
            'sent_at' => time(),
            'tries'   => 0,
        ]]);

        return null;
    }

    /** True for the last emailed code of $purpose (spent on success; 5 wrong tries spend it too). */
    public static function checkEmailCode(User $user, string $purpose, string $input): bool
    {
        $key  = self::emailKey($purpose);
        $data = session($key);
        if (! is_array($data) || ($data['user'] ?? null) !== $user->id || ($data['expires'] ?? 0) < time()) {
            return false;
        }

        $input = preg_replace('/\s+/', '', $input);
        if (preg_match('/^\d{6}$/', (string) $input) && hash_equals($data['hash'], hash('sha256', $input))) {
            session()->forget($key);
            return true;
        }

        $data['tries']++;
        $data['tries'] >= self::EMAIL_CODE_TRIES ? session()->forget($key) : session([$key => $data]);

        return false;
    }

    public static function hasPendingEmailCode(string $purpose): bool
    {
        $data = session(self::emailKey($purpose));

        return is_array($data) && ($data['expires'] ?? 0) >= time();
    }

    /** The second step of the sign-in, for the user's method; a recovery code always works. */
    public static function checkForLogin(User $user, string $input): bool
    {
        if (self::method($user) === self::METHOD_EMAIL) {
            return self::checkEmailCode($user, 'login', $input) || self::useRecoveryCode($user, trim($input));
        }

        return self::check($user, $input);
    }

    /** For changes in the settings page: the user's current method (or a recovery code). */
    public static function checkForManage(User $user, string $input): bool
    {
        if (self::method($user) === self::METHOD_EMAIL) {
            return self::checkEmailCode($user, 'manage', $input) || self::useRecoveryCode($user, trim($input));
        }

        return self::check($user, $input);
    }

    private static function emailKey(string $purpose): string
    {
        return 'two_factor.email_code.' . (array_key_exists($purpose, self::PURPOSES) ? $purpose : 'login');
    }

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
            'two_factor_method'         => self::METHOD_TOTP,
            'two_factor_secret'         => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => json_encode(array_map([self::class, 'hash'], $codes)),
            'two_factor_confirmed_at'   => now(),
            'two_factor_last_step'      => $step,
        ])->save();

        return $codes;
    }

    /** Turns email codes on (the user just typed an emailed code). Returns the recovery codes, shown once. */
    public static function enableEmail(User $user): array
    {
        $codes = self::newRecoveryCodes();

        $user->forceFill([
            'two_factor_method'         => self::METHOD_EMAIL,
            'two_factor_secret'         => null,
            'two_factor_recovery_codes' => json_encode(array_map([self::class, 'hash'], $codes)),
            'two_factor_confirmed_at'   => now(),
            'two_factor_last_step'      => null,
        ])->save();

        return $codes;
    }

    public static function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_method'         => null,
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

    public static function useRecoveryCode(User $user, string $input): bool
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
