<?php

namespace App\Services;

/**
 * The Git repository and branch a user may import from.
 *
 * Allowed: https://host/path, ssh://user@host/path and git@host:owner/repo.git. Everything else
 * Git would accept (local folders, file://, ext::…, options starting with "-") is refused.
 */
final class GitSource
{
    private const HOST = '[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?';
    private const PORT = '(?::[0-9]{1,5})?';
    private const PATH = '[A-Za-z0-9._\~%+@\/-]+';

    public static function isValidUrl(string $url): bool
    {
        if (strlen($url) > 2000 || str_contains($url, '..')) {
            return false;
        }

        $login = '(?:[A-Za-z0-9._\~%+=-]+(?::[A-Za-z0-9._\~%+=!*-]*)?@)?';
        $user  = '(?:[A-Za-z0-9_][A-Za-z0-9._-]*@)?';

        return preg_match('/\Ahttps:\/\/' . $login . self::HOST . self::PORT . '\/' . self::PATH . '\z/', $url) === 1
            || preg_match('/\Assh:\/\/' . $user . self::HOST . self::PORT . '\/' . self::PATH . '\z/', $url) === 1
            || preg_match('/\Agit@' . self::HOST . ':(?!-)' . self::PATH . '\z/', $url) === 1;
    }

    public static function isValidBranch(string $branch): bool
    {
        return strlen($branch) <= 255
            && ! str_contains($branch, '..')
            && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._\/+#@-]*\z/', $branch) === 1;
    }

    /**
     * Split a login out of an https URL (https://user:token@host/…), so the token is never a
     * command argument, a log line or a saved field.
     *
     * @return array{url:string,host:string,username:string,password:string} empty login when there is none
     */
    public static function withoutLogin(string $url): array
    {
        if (! preg_match('/\Ahttps:\/\/([^\/@]+)@(([^\/]+)\/.*)\z/s', $url, $m)) {
            return ['url' => $url, 'host' => '', 'username' => '', 'password' => ''];
        }

        [$username, $password] = array_pad(explode(':', $m[1], 2), 2, '');

        return [
            'url'      => 'https://' . $m[2],
            'host'     => $m[3],
            'username' => rawurldecode($username),
            'password' => rawurldecode($password),
        ];
    }
}
