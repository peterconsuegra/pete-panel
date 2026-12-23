<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Health and version of the Docker stack (wp-pete-docker) this panel runs on.
 *
 * The panel's own update (/admin/update) only moves the Laravel app to a new
 * tag. Fixes in the stack itself (the Apache image, its CGIs) reach a server
 * only through `git pull` + a rebuild in the wp-pete-docker folder, so the
 * panel has to tell the admin when that is needed.
 *
 * It probes the reload CGI (APACHE_RELOAD_URL) WITHOUT the reload secret: the
 * CGI then answers "Forbidden" and reloads nothing. Stacks from 1.1 on send
 * their version in an X-Pete-Stack header with that answer.
 */
class DockerStack
{
    /**
     * Oldest stack this panel is happy with. 1.1: Apache survives restarts (stale
     * mod_cgid socket). 1.3: passwords and API keys masked in the firewall log, and
     * the reload CGI reports a config Apache rejected (WP Sites → Hardening undoes it).
     * 1.4: the PHP container's start-up and permissions, with a helper for the firewall log.
     */
    public const REQUIRED_VERSION = '1.4';

    /**
     * Only in the PHP image, from stack 1.4 on. The version above comes from the Apache image, so
     * this tells whether the PHP one was rebuilt too.
     */
    public const PHP_IMAGE_MARK = '/usr/local/sbin/pete-modsec-log';

    public const STATE_OK          = 'ok';
    public const STATE_OUTDATED    = 'outdated';     // image older than REQUIRED_VERSION
    public const STATE_CGI_DOWN    = 'cgi_down';     // 503: Apache cannot run its CGIs
    public const STATE_UNREACHABLE = 'unreachable';  // no answer from the apache container
    public const STATE_NOT_DOCKER  = 'not_docker';

    private const CACHE_KEY         = 'pete.docker_stack.status';
    private const CACHE_SECONDS     = 60;
    private const RELOAD_FAILED_KEY = 'pete.docker_stack.reload_failed_at';

    /**
     * @return array{state:string, version:?string, http:?int, required:string, php_outdated:bool, reload_failed_at:?string}
     */
    public static function status(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        $status = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => self::probe());
        $status['reload_failed_at'] = Cache::get(self::RELOAD_FAILED_KEY);

        return $status;
    }

    public static function needsAttention(array $status): bool
    {
        return in_array($status['state'], [
            self::STATE_OUTDATED,
            self::STATE_CGI_DOWN,
            self::STATE_UNREACHABLE,
        ], true) || !empty($status['reload_failed_at']);
    }

    /** Called by ApacheReloader after every reload attempt. */
    public static function recordReload(bool $ok, ?int $http): void
    {
        if ($ok) {
            Cache::forget(self::RELOAD_FAILED_KEY);
            return;
        }

        Cache::put(self::RELOAD_FAILED_KEY, now()->toDateTimeString(), now()->addDays(7));
        Cache::forget(self::CACHE_KEY);
        Log::warning('Apache reload failed', ['http' => $http]);
    }

    /** The folder holding wp-pete-docker on this machine, for the commands we show. */
    public static function stackFolder(): string
    {
        $environment = (string) (new PeteOption())->get_meta_value('environment');

        return $environment === 'production' ? '/opt/pete-panel' : 'your wp-pete-docker folder';
    }

    public static function updateCommand(): string
    {
        return 'cd ' . self::commandFolder()
            . ' && git pull && docker compose build apache php && docker compose up -d --no-deps apache php';
    }

    public static function restartCgiCommand(): string
    {
        return 'cd ' . self::commandFolder() . ' && docker compose exec apache apache2ctl graceful';
    }

    private static function commandFolder(): string
    {
        $folder = self::stackFolder();

        return str_starts_with($folder, '/') ? $folder : '<wp-pete-docker folder>';
    }

    private static function probe(): array
    {
        $result = [
            'state'    => self::STATE_OK,
            'version'  => null,
            'http'     => null,
            'required' => self::REQUIRED_VERSION,
            'php_outdated' => ! is_file((string) config('pete.php_image_mark', self::PHP_IMAGE_MARK)),
        ];

        if ((string) (new PeteOption())->get_meta_value('os') !== 'docker') {
            $result['state'] = self::STATE_NOT_DOCKER;
            return $result;
        }

        $url = (string) env('APACHE_RELOAD_URL');
        if ($url === '') {
            $result['state'] = self::STATE_UNREACHABLE;
            return $result;
        }

        try {
            // No X-Reload-Secret on purpose: the CGI only reports, never reloads.
            $response = Http::timeout(8)->get($url);
        } catch (Throwable $e) {
            Log::warning('Docker stack probe failed: ' . $e->getMessage());
            $result['state'] = self::STATE_UNREACHABLE;
            return $result;
        }

        $result['http']    = $response->status();
        $version           = trim((string) $response->header('X-Pete-Stack'));
        $result['version'] = ($version !== '' && $version !== 'unknown') ? $version : null;

        if ($response->status() === 503) {
            $result['state'] = self::STATE_CGI_DOWN;
        } elseif (!$response->successful()) {
            $result['state'] = self::STATE_UNREACHABLE;
        } elseif ($result['version'] === null || version_compare($result['version'], self::REQUIRED_VERSION, '<') || $result['php_outdated']) {
            $result['state'] = self::STATE_OUTDATED;
        }

        return $result;
    }
}
