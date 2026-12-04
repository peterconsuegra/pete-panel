<?php

namespace App\Services;

/**
 * Time-based one-time passwords (RFC 6238: 6 digits, 30 seconds, HMAC-SHA1),
 * the codes Google Authenticator, 1Password, Authy or Microsoft Authenticator
 * show. No library: the in-app update does not run composer.
 */
class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new random secret, base32 (what the authenticator app asks for). */
    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    /** The code for a time step (default: now). */
    public static function code(string $secret, ?int $step = null): string
    {
        $step ??= self::currentStep();
        $key    = self::base32Decode($secret);
        $hash   = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value  = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The time step the code belongs to, or null when it is wrong. One step of
     * clock drift either way is accepted; a step at or before $lastStep is not,
     * so a code works only once.
     */
    public static function verify(string $secret, string $code, ?int $lastStep = null, int $window = 1, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{' . self::DIGITS . '}$/', (string) $code)) {
            return null;
        }

        $current = $now !== null ? intdiv($now, self::PERIOD) : self::currentStep();
        for ($step = $current - $window; $step <= $current + $window; $step++) {
            if ($lastStep !== null && $step <= $lastStep) {
                continue;
            }
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /** otpauth:// link: tapped on a phone, it opens the authenticator app with everything filled in. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /** "JBSW Y3DP EHPK 3PXP": easier to type by hand. */
    public static function groupSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    public static function currentStep(): int
    {
        return intdiv(time(), self::PERIOD);
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $data): string
    {
        $data = strtoupper(preg_replace('/[\s=-]+/', '', $data));
        $bits = '';
        foreach (str_split($data) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                continue;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
