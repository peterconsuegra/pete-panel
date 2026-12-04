<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Extra WordPress security for one site, switched on and off from the sites list:
 *
 *  - Apache (a <Directory> file next to the site's vhost, so it covers HTTP and HTTPS):
 *      · no PHP runs from wp-content/uploads (where uploaded web shells land);
 *      · xmlrpc.php is closed (password guessing and pingback abuse);
 *      · debug.log, error_log, .user.ini, wp-config.php backups, readme.html and
 *        license.txt are not served (they leak paths, versions and secrets);
 *  - WordPress (a must-use plugin): DISALLOW_FILE_EDIT, so a stolen admin account
 *    cannot edit theme or plugin PHP from wp-admin; XML-RPC off; no X-Pingback header.
 *
 * Off removes both files. Nothing else in the site is changed.
 */
class SiteHardening
{
    public const MU_PLUGIN = 'pete-hardening.php';

    public static function enable(Site $site): void
    {
        self::assertSupported($site);

        $conf     = self::confPath($site);
        $link     = self::enabledPath($site);
        $muPlugin = self::muPluginPath($site);

        if (! is_dir(dirname($muPlugin)) && ! @mkdir(dirname($muPlugin), 0755, true)) {
            throw new RuntimeException('Cannot create wp-content/mu-plugins in the site.');
        }
        if (@file_put_contents($muPlugin, self::muPlugin()) === false) {
            throw new RuntimeException('Cannot write the must-use plugin in wp-content/mu-plugins.');
        }
        if (@file_put_contents($conf, self::apacheConf($site)) === false) {
            @unlink($muPlugin);
            throw new RuntimeException('Cannot write the Apache configuration.');
        }
        if (! is_link($link) && ! file_exists($link) && ! @symlink($conf, $link)) {
            @unlink($conf);
            @unlink($muPlugin);
            throw new RuntimeException('Cannot enable the Apache configuration.');
        }

        if (! Site::reload_server_ok()) {
            // Apache did not take it: leave the site exactly as it was.
            @unlink($link);
            @unlink($conf);
            @unlink($muPlugin);
            Site::reload_server_ok();
            throw new RuntimeException('Apache did not accept the hardening rules, so nothing was changed. See Server Status.');
        }

        $site->forceFill(['hardened' => true])->save();
        Log::info('WordPress hardening on.', ['site_id' => $site->id, 'site' => $site->name]);
    }

    public static function disable(Site $site): void
    {
        self::assertSupported($site, false);

        @unlink(self::enabledPath($site));
        @unlink(self::confPath($site));
        @unlink(self::muPluginPath($site));

        Site::reload_server_ok();

        $site->forceFill(['hardened' => false])->save();
        Log::info('WordPress hardening off.', ['site_id' => $site->id, 'site' => $site->name]);
    }

    /** For a deleted site: only the Apache files (the site folder is gone). */
    public static function forget(Site $site): void
    {
        if (! self::validName($site->name)) {
            return;
        }
        $hadConf = is_file(self::confPath($site));
        @unlink(self::enabledPath($site));
        @unlink(self::confPath($site));
        if ($hadConf) {
            Site::reload_server_ok();
        }
    }

    /** What the toggle does, for the confirmation dialog. */
    public static function summary(): array
    {
        return [
            'No PHP runs from wp-content/uploads',
            'xmlrpc.php closed (Jetpack and the WordPress mobile app need it)',
            'debug.log, error_log, .user.ini, wp-config backups, readme.html and license.txt not served',
            'Theme and plugin file editor off in wp-admin (DISALLOW_FILE_EDIT)',
        ];
    }

    public static function apacheConf(Site $site): string
    {
        $root = self::siteRoot($site);

        return <<<CONF
# Pete Panel: WordPress hardening for {$site->name} (WP Sites → Hardening).
# Written by the panel: switch it off there instead of editing this file.
<Directory "{$root}">
    # XML-RPC: password guessing and pingback abuse
    <Files "xmlrpc.php">
        Require all denied
    </Files>
    # Logs, PHP settings, config backups and version files
    <FilesMatch "(?i)^(?:debug\\.log|error_log|\\.user\\.ini|wp-config\\.php\\.(?:bak|old|orig|save|swp|txt)|wp-config\\.php~|readme\\.html|license\\.txt)$">
        Require all denied
    </FilesMatch>
</Directory>
<Directory "{$root}/wp-content/uploads">
    # Uploads hold media only: a PHP file there is a web shell
    <FilesMatch "(?i)\\.(?:php\\d?|phtml|pht|phar|phps)$">
        Require all denied
    </FilesMatch>
</Directory>

CONF;
    }

    public static function muPlugin(): string
    {
        return <<<'PHP'
<?php
/**
 * Plugin Name: Pete Panel hardening
 * Description: Turned on from Pete Panel (WP Sites → Hardening): the theme and plugin file editor is off and XML-RPC is closed. Switch it off in Pete Panel, not by deleting this file.
 * Author: Pete Panel
 */

if (! defined('ABSPATH')) {
    exit;
}

if (! defined('DISALLOW_FILE_EDIT')) {
    define('DISALLOW_FILE_EDIT', true);
}

add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', '__return_empty_array');
add_filter('wp_headers', function ($headers) {
    unset($headers['X-Pingback']);
    return $headers;
});

PHP;
    }

    private static function assertSupported(Site $site, bool $needFolder = true): void
    {
        $options = new PeteOption();
        if ($options->get_meta_value('os') !== 'docker' || $options->get_meta_value('server') !== 'apache') {
            throw new RuntimeException('Hardening needs the Docker + Apache stack.');
        }
        if ($site->app_name !== 'WordPress') {
            throw new RuntimeException('Hardening is for WordPress sites.');
        }
        if (! self::validName($site->name)) {
            throw new RuntimeException('Unexpected site folder name.');
        }
        if ($needFolder && ! is_file(self::siteRoot($site) . '/wp-config.php')) {
            throw new RuntimeException('The site folder has no wp-config.php.');
        }
    }

    private static function validName(?string $name): bool
    {
        return is_string($name) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $name) === 1;
    }

    private static function siteRoot(Site $site): string
    {
        $appRoot = rtrim((string) (new PeteOption())->get_meta_value('app_root'), '/') ?: '/var/www/html';

        return $appRoot . '/' . $site->name;
    }

    private static function confPath(Site $site): string
    {
        $dir = rtrim((string) (new PeteOption())->get_meta_value('server_conf'), '/') ?: '/etc/apache2/sites-available';

        return $dir . '/' . $site->name . '-pete-hardening.conf';
    }

    private static function enabledPath(Site $site): string
    {
        $available = rtrim((string) (new PeteOption())->get_meta_value('server_conf'), '/') ?: '/etc/apache2/sites-available';

        return dirname($available) . '/sites-enabled/' . $site->name . '-pete-hardening.conf';
    }

    private static function muPluginPath(Site $site): string
    {
        return self::siteRoot($site) . '/wp-content/mu-plugins/' . self::MU_PLUGIN;
    }
}
