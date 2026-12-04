<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\User;
use App\Services\CertbotIssuer;
use App\Services\PeteOption;
use App\Services\PeteService;
use App\Services\SslCertificate;
use Carbon\Carbon;
use App\Models\SystemAlert;
use App\Services\AdminNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Renews every site's certificate before it expires. The scheduler runs it daily
 * (app/Console/Kernel.php). For each site with SSL on it reads the certificate the site
 * serves, saves its expiry (sites.ssl_expires_at) and, when it ends within --days (30 by
 * default, Let's Encrypt's own renewal window) or none is served, asks Apache's certbot for a
 * new one (CertbotIssuer). Only a confirmed new certificate updates ssl_created_at, so a
 * failed renewal is tried again on the next run.
 */
class RenewSslCommand extends Command
{
    protected $signature = 'sites:renew-ssl
        {--dry-run : Only list what would be renewed (also outside production)}
        {--days=30 : Renew certificates that expire within N days}
        {--site= : Only this site (ID or domain)}
        {--email= : Email to use when issuing (fallbacks to first admin / mail.from.address)}';

    protected $description = 'Renew the SSL certificates of sites that expire within N days (30 by default).';

    public function __construct(
        protected PeteService $pete,
        protected PeteOption  $peteOptions
    ) {
        parent::__construct();
    }

    /**
     * Whether a certificate that expires at $expiresAt (null: none served) needs renewing now.
     */
    public static function isDue(?Carbon $expiresAt, int $days, ?Carbon $now = null): bool
    {
        return $expiresAt === null || $expiresAt->lte(($now ?? now())->copy()->addDays($days));
    }

    public static function alertFingerprint(string $domain): string
    {
        return 'ssl:' . strtolower($domain);
    }

    /**
     * Tells the admin a certificate did not renew. The job runs every night, so while it
     * keeps failing the admin gets one reminder a day (20 h cooldown) until it renews.
     */
    public static function alertFailure(Site $site, string $domain, ?Carbon $expiresAt): void
    {
        if ($expiresAt) {
            $left  = (int) floor(now()->diffInHours($expiresAt, false) / 24);
            $state = $expiresAt->isPast()
                ? "Its certificate EXPIRED on {$expiresAt->toDateTimeString()} UTC: visitors see a security error now."
                : "Its certificate expires on {$expiresAt->toDateTimeString()} UTC ({$left} days left).";
        } else {
            $state = 'The site serves no valid certificate for this domain.';
        }

        AdminNotifier::raise(
            SystemAlert::TYPE_SSL_RENEWAL,
            self::alertFingerprint($domain),
            "SSL renewal failed for {$domain}",
            "Pete could not renew the SSL certificate of {$domain}. {$state}\n\n"
                . "Pete tries again every night at 03:00 (Bogotá). Common causes: the domain's DNS no longer points to this server, "
                . "port 80 is blocked, or Let's Encrypt rate limits.\n\n"
                . "To retry now: Pete Panel → WP Sites → {$domain} → Generate SSL. Details: storage/logs/laravel.log.",
            ['domain' => $domain, 'expires_at' => $expiresAt?->toIso8601String()],
            $site->id,
            20
        );
    }

    public function handle(): int
    {
        $days   = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        // A real renewal needs certbot on a production server with a PRO license (as the
        // controller); a dry run only reads certificates, so it runs anywhere.
        if (! $dryRun) {
            if ($this->peteOptions->get_meta_value('environment') !== 'production') {
                $this->error('This feature is only available in the production environment.');
                return self::FAILURE;
            }
            if (! $this->pete->checkPeteLicense()) {
                $this->error('This feature is only available in the PRO version.');
                if (Site::query()->where('ssl', true)->exists()) {
                    AdminNotifier::raise(
                        SystemAlert::TYPE_SSL_BLOCKED,
                        'ssl-renewal-blocked',
                        'SSL certificates cannot renew: the Pete license check failed',
                        "The daily SSL renewal stopped because the Pete PRO license could not be validated, so no certificate on this server will renew and sites will show security errors when they expire.\n\nCheck the license in Pete Panel. The check runs again every night.",
                        [],
                        null,
                        20
                    );
                }
                return self::FAILURE;
            }
        }

        $emailOpt    = (string) ($this->option('email') ?? '');
        $issuerEmail = $emailOpt !== ''
            ? $emailOpt
            : (
                User::query()->where('admin', true)->value('email')
                ?? config('mail.from.address')
                ?? 'unknown@example.com'
            );

        $this->info("Renewing certificates that expire within {$days} days | Email: {$issuerEmail}" . ($dryRun ? ' | DRY RUN' : ''));

        $query = Site::query()->where('ssl', true)->orderBy('id');
        if ($only = (string) $this->option('site')) {
            ctype_digit($only) ? $query->whereKey((int) $only) : $query->where('url', $only);
        }

        $counts = ['checked' => 0, 'valid' => 0, 'renewed' => 0, 'failed' => 0];

        $query->chunkById(200, function ($sites) use (&$counts, $days, $dryRun, $issuerEmail) {
            foreach ($sites as $site) {
                $domain = trim((string) $site->url);
                if ($domain === '') {
                    continue;
                }
                $counts['checked']++;

                $expiresAt = SslCertificate::expiresAt($domain);
                if ($expiresAt && ! $dryRun) {
                    $site->ssl_expires_at = $expiresAt;
                    $site->save();
                }

                if (! self::isDue($expiresAt, $days)) {
                    $counts['valid']++;
                    $this->line("OK      {$domain}: valid until {$expiresAt->toDateTimeString()} UTC.");
                    if (! $dryRun) {
                        AdminNotifier::resolve(self::alertFingerprint($domain));
                    }
                    continue;
                }

                $why = $expiresAt ? "expires {$expiresAt->toDateTimeString()} UTC" : 'no certificate served';
                if ($dryRun) {
                    $this->line("RENEW   {$domain}: {$why} (dry run, nothing changed).");
                    continue;
                }

                $this->line("RENEW   {$domain}: {$why}, asking certbot …");
                try {
                    $issued   = CertbotIssuer::run($domain, $issuerEmail);
                    $newUntil = $issued ? SslCertificate::expiresAt($domain) : null;
                } catch (\Throwable $e) {
                    $issued   = false;
                    $newUntil = null;
                    Log::error('SSL renewal failed from command.', ['site_id' => $site->id, 'domain' => $domain, 'error' => $e->getMessage()]);
                }

                if ($issued && $newUntil && (! $expiresAt || $newUntil->gt($expiresAt))) {
                    $site->ssl_created_at = now();
                    $site->ssl_expires_at = $newUntil;
                    $site->save();
                    $counts['renewed']++;
                    Log::info('SSL renewed from command.', ['site_id' => $site->id, 'domain' => $domain, 'expires_at' => $newUntil->toIso8601String()]);
                    $this->info("RENEWED {$domain}: valid until {$newUntil->toDateTimeString()} UTC.");
                    AdminNotifier::resolve(self::alertFingerprint($domain));
                } else {
                    $counts['failed']++;
                    Log::error('SSL renewal did not produce a new certificate.', ['site_id' => $site->id, 'domain' => $domain, 'certbot_ok' => $issued]);
                    $this->error("FAILED  {$domain}: no new certificate (see storage/logs/laravel.log); tried again on the next run.");
                    self::alertFailure($site, $domain, $expiresAt);
                }
            }
        });

        $this->info(sprintf(
            'Done. Checked %d, valid %d, renewed %d, failed %d.',
            $counts['checked'],
            $counts['valid'],
            $counts['renewed'],
            $counts['failed']
        ));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
