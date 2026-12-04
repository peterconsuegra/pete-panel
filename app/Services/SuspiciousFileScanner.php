<?php

namespace App\Services;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Finds files in a WordPress site that look like a break-in:
 *
 *  - php_in_uploads: an executable PHP file under wp-content/uploads, where WordPress only
 *    stores media (the classic place for an uploaded web shell);
 *  - htaccess_handler: an .htaccess under uploads that makes other files run as PHP;
 *  - signature: a PHP file with web-shell code (eval of decoded data, running request input,
 *    known shell names, hidden includes). Only files changed since the last scan are read;
 *  - core_modified / core_extra: WordPress core files that differ from wordpress.org's
 *    checksums, or that core does not have (wp core verify-checksums).
 *
 * Read-only: it never changes or deletes a file.
 */
class SuspiciousFileScanner
{
    public const PHP_EXTENSIONS = ['php', 'phtml', 'pht', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps'];

    /** Directories never walked: caches and VCS, relative to the site root. */
    private const SKIP_DIRS = ['.git', 'node_modules', 'wp-content/cache', 'wp-content/et-cache', 'wp-content/upgrade-temp-backup'];

    /**
     * Plugin caches that legitimately compile templates to PHP inside uploads. Files there
     * are not reported for being PHP, only when they carry web-shell code.
     */
    public const UPLOADS_PHP_CACHES = [
        'wp-content/uploads/cache/wpml/twig/', // WPML: compiled Twig templates
    ];

    /** Bigger files are not read for signatures (bundled libraries, data dumps). */
    private const MAX_READ_BYTES = 3 * 1024 * 1024;

    /** name => regex. Strict on purpose: each one is rare in legitimate plugins. */
    public const SIGNATURES = [
        'eval of decoded data'          => '/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin|convert_uudecode)\s*\(/i',
        'eval of request input'         => '/\b(?:eval|assert|create_function)\s*\(\s*(?:stripslashes\s*\(\s*)?\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\b/i',
        'shell command from request'    => '/\b(?:system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(\s*(?:stripslashes\s*\(\s*)?\$_(?:GET|POST|REQUEST|COOKIE)\b/i',
        'request input called as code'  => '/\$_(?:GET|POST|REQUEST|COOKIE)\s*\[\s*[\'"][^\'"]+[\'"]\s*\]\s*\(/',
        'known web shell'               => '/\b(?:FilesMan|b374k|r57shell|c99shell|WSO\s+\d|AlfaShell|Alfa-?Team|IndoXploit|0x1999)\b/i',
        'hidden include'                => '/@?(?:include|require)(?:_once)?\s*\(?\s*["\'](?:\\\\[0-7]{3}|\\\\x[0-9a-f]{2}){4,}/i',
        'include of an image file'      => '/\b(?:include|require)(?:_once)?\s*\(?\s*["\'][^"\']+\.(?:ico|png|jpe?g|gif)["\']/i',
    ];

    /**
     * @return list<array{path:string,kind:string,detail:string}>
     */
    public static function scan(string $root, ?int $changedSince = null, bool $checkCore = true): array
    {
        $root     = rtrim($root, '/');
        $findings = [];

        foreach (self::walk($root) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            $ext  = strtolower($file->getExtension());
            $inUploads = str_starts_with($path, 'wp-content/uploads/');

            if ($inUploads && in_array($ext, self::PHP_EXTENSIONS, true) && ! self::inPhpCache($path)) {
                if (! self::isHarmlessStub($file)) {
                    $findings[] = ['path' => $path, 'kind' => 'php_in_uploads', 'detail' => 'PHP file inside wp-content/uploads, where WordPress only keeps media'];
                }
                continue; // reported already; no need to read it for signatures
            }

            if ($inUploads && $file->getFilename() === '.htaccess') {
                $content = self::read($file);
                if ($content !== null && preg_match('/^\s*(?:AddHandler|SetHandler|AddType)\b[^\n]*(?:php|x-httpd)/im', $content)) {
                    $findings[] = ['path' => $path, 'kind' => 'htaccess_handler', 'detail' => '.htaccess in uploads makes files run as PHP'];
                }
                continue;
            }

            if (! in_array($ext, self::PHP_EXTENSIONS, true)) {
                continue;
            }
            if ($changedSince !== null && max((int) $file->getMTime(), (int) $file->getCTime()) < $changedSince) {
                continue;
            }

            $content = self::read($file);
            if ($content !== null && ($signature = self::signature($content)) !== null) {
                $findings[] = ['path' => $path, 'kind' => 'signature', 'detail' => "Web-shell code: {$signature}"];
            }
        }

        if ($checkCore) {
            array_push($findings, ...self::coreChecksums($root));
        }

        return $findings;
    }

    /** The first signature the PHP code matches, or null. */
    public static function signature(string $content): ?string
    {
        foreach (self::SIGNATURES as $name => $regex) {
            if (preg_match($regex, $content)) {
                return $name;
            }
        }

        return null;
    }

    public static function inPhpCache(string $path): bool
    {
        foreach (self::UPLOADS_PHP_CACHES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tiny guard files plugins drop in uploads folders: "<?php // Silence is golden."
     * or a script that only sends a 403/404 header and stops (WPForms). Nothing else.
     */
    public static function isHarmlessStub(SplFileInfo $file): bool
    {
        if ($file->getSize() > 300) {
            return false;
        }
        $content = self::read($file);
        if ($content === null) {
            return false;
        }
        $code = preg_replace(['~/\*.*?\*/~s', '~(?://|#)[^\n]*~', '~<\?php|\?>~i'], '', $content);

        foreach (explode(';', (string) $code) as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            $onlyHeader = preg_match('/^(?:header|http_response_code)\s*\(/i', $statement)
                && ! preg_match('/\$_(?:GET|POST|REQUEST|COOKIE|FILES)|\b(?:eval|assert|include|require|exec|system|passthru|base64_decode)\b/i', $statement);
            if (! $onlyHeader && ! preg_match('/^(?:exit|die)\b\s*(?:\(\s*\))?$/i', $statement)) {
                return false;
            }
        }

        return true;
    }

    /**
     * WordPress core files that differ from the official checksums. Needs wp-cli and
     * api.wordpress.org; when either is missing the check is skipped (empty result).
     *
     * @return list<array{path:string,kind:string,detail:string}>
     */
    public static function coreChecksums(string $root): array
    {
        if (! is_file($root . '/wp-includes/version.php')) {
            return [];
        }

        try {
            $process = new Process(
                ['wp', 'core', 'verify-checksums', '--path=' . $root, '--skip-plugins', '--skip-themes'],
                $root,
                ['HOME' => sys_get_temp_dir(), 'WP_CLI_CACHE_DIR' => sys_get_temp_dir() . '/wp-cli-cache'],
                null,
                180
            );
            $process->run();
        } catch (Throwable $e) {
            return [];
        }

        return self::parseChecksumOutput($process->getOutput() . "\n" . $process->getErrorOutput());
    }

    /** @return list<array{path:string,kind:string,detail:string}> */
    public static function parseChecksumOutput(string $output): array
    {
        $findings = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match("/File doesn't verify against checksum:\s*(\S.*)$/", $line, $m)) {
                $findings[] = ['path' => trim($m[1]), 'kind' => 'core_modified', 'detail' => 'WordPress core file differs from the official version'];
            } elseif (preg_match('/File should not exist:\s*(\S.*)$/', $line, $m)) {
                $findings[] = ['path' => trim($m[1]), 'kind' => 'core_extra', 'detail' => 'File inside wp-admin/wp-includes that WordPress core does not have'];
            }
        }

        return $findings;
    }

    /** @return iterable<SplFileInfo> */
    private static function walk(string $root): iterable
    {
        if (! is_dir($root)) {
            return [];
        }

        $skip = array_map(fn ($dir) => $root . '/' . $dir, self::SKIP_DIRS);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                fn (SplFileInfo $current) => ! ($current->isDir() && in_array($current->getPathname(), $skip, true))
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD // unreadable dirs are skipped, not fatal
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                yield $file;
            }
        }
    }

    private static function read(SplFileInfo $file): ?string
    {
        if ($file->getSize() > self::MAX_READ_BYTES || ! $file->isReadable()) {
            return null;
        }
        $content = @file_get_contents($file->getPathname());

        return $content === false ? null : $content;
    }
}
