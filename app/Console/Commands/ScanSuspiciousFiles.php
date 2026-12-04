<?php

namespace App\Console\Commands;

use App\Models\Option;
use App\Models\Site;
use App\Models\SystemAlert;
use App\Services\AdminNotifier;
use App\Services\PeteOption;
use App\Services\SuspiciousFileScanner;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Daily scan of every WordPress site for files that look like a break-in
 * (SuspiciousFileScanner). Each new finding becomes an alert, and one email lists them.
 * A finding is reported once per file version: the alert's fingerprint carries the file's
 * hash, so a cleared alert comes back only if the file changes.
 */
class ScanSuspiciousFiles extends Command
{
    protected $signature = 'security:scan-files
        {--site= : Only this site (ID or domain)}
        {--full : Read every PHP file, not only the ones changed since the last scan}
        {--no-core : Skip the WordPress core checksum check}
        {--dry-run : List findings only: no alerts, no email, no scan date saved}';

    protected $description = 'Scan WordPress sites for suspicious files (PHP in uploads, web-shell code, modified core files).';

    /** Files in one email; the rest stay listed in Notifications. */
    private const EMAIL_LIMIT = 25;

    public function handle(): int
    {
        $appRoot = rtrim((string) (new PeteOption())->get_meta_value('app_root'), '/');
        $dryRun  = (bool) $this->option('dry-run');

        $query = Site::query()->orderBy('id');
        if ($only = (string) $this->option('site')) {
            ctype_digit($only) ? $query->whereKey((int) $only) : $query->where('url', $only);
        }

        /** @var Collection<int,SystemAlert> $newAlerts */
        $newAlerts = collect();
        $scanned   = 0;

        foreach ($query->get() as $site) {
            $root = $appRoot . '/' . $site->name;
            if ($site->name === '' || ! is_file($root . '/wp-config.php')) {
                continue; // not a WordPress install on this server
            }
            $scanned++;

            $stampKey = 'security_scan_at_' . $site->id;
            $last     = (int) Option::get_meta_value($stampKey);
            // An hour of overlap so a file written while the last scan ran is not missed.
            $since    = ($this->option('full') || $last === 0) ? null : $last - 3600;
            $started  = time();

            $findings = SuspiciousFileScanner::scan($root, $since, ! $this->option('no-core'));
            $this->line(sprintf('%-40s %s, %d finding(s)', $site->url, $since === null ? 'full scan' : 'changed files', count($findings)));

            foreach ($findings as $finding) {
                $hash        = @sha1_file($root . '/' . $finding['path']) ?: 'gone';
                $fingerprint = 'file:' . $site->id . ':' . sha1($finding['path']) . ':' . $hash;

                $known = SystemAlert::query()->where('fingerprint', $fingerprint)->exists();
                $this->line(sprintf('  %s %-16s %s  (%s)', $known ? 'known' : 'NEW  ', $finding['kind'], $finding['path'], $finding['detail']));
                if ($known || $dryRun) {
                    continue;
                }

                $alert = AdminNotifier::raise(
                    SystemAlert::TYPE_FILE,
                    $fingerprint,
                    "Suspicious file on {$site->url}: {$finding['path']}",
                    "{$finding['detail']}.\n\nSite: {$site->url}\nFile: {$root}/{$finding['path']}\nSHA-1: {$hash}\n\n"
                        . "Open the file and check it. If nobody on your team put it there, the site may be compromised: "
                        . "restore it from a clean backup, update WordPress and its plugins, and change the passwords. "
                        . "Clear the alert once checked; it comes back only if the file changes.",
                    ['site' => $site->url, 'path' => $finding['path'], 'kind' => $finding['kind'], 'sha1' => $hash],
                    $site->id,
                    24 * 365 * 10, // one alert per file version, ever
                    false          // one email for the whole scan, below
                );
                if ($alert) {
                    $newAlerts->push($alert);
                }
            }

            if (! $dryRun) {
                Option::create_or_update_meta($stampKey, (string) $started);
            }
        }

        if ($newAlerts->isNotEmpty()) {
            $sites   = $newAlerts->pluck('site_id')->unique()->count();
            $more    = $newAlerts->count() - self::EMAIL_LIMIT;
            $subject = sprintf('%d suspicious file(s) on %d site(s)', $newAlerts->count(), $sites)
                . ($more > 0 ? " ({$more} more in the panel)" : '');
            AdminNotifier::email($newAlerts->take(self::EMAIL_LIMIT)->values(), $subject);
        }

        $this->info(sprintf('Done. Scanned %d site(s), %d new finding(s)%s.', $scanned, $newAlerts->count(), $dryRun ? ' (dry run)' : ''));

        return self::SUCCESS;
    }
}
