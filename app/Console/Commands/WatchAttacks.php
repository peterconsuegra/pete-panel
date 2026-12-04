<?php

namespace App\Console\Commands;

use App\Models\Option;
use App\Models\SystemAlert;
use App\Services\AdminNotifier;
use App\Services\ModSecAttackWatcher;
use Illuminate\Console\Command;

/**
 * Hourly: reads what ModSecurity blocked since the last run and alerts the admin about
 * every IP blocked at least the threshold (Notifications, 20 by default) times. One
 * email per run; the same IP is reported at most once a day.
 */
class WatchAttacks extends Command
{
    protected $signature = 'security:watch-attacks
        {--threshold= : Blocked requests per IP that raise an alert (default: the Notifications setting)}
        {--from-start : Read the whole current log, not only what is new}
        {--dry-run : Only print what would be reported (the read position is not saved)}
        {--log= : Audit log to read (default: Apache\'s ModSecurity audit log)}';

    protected $description = 'Alert the admin about IPs the firewall (ModSecurity) blocked many times since the last run.';

    private const STATE_OPTION = 'security_modsec_state';

    public function handle(): int
    {
        $dryRun    = (bool) $this->option('dry-run');
        $threshold = max(1, (int) ($this->option('threshold') ?: AdminNotifier::settings()['attack_threshold']));
        $state     = json_decode((string) Option::get_meta_value(self::STATE_OPTION), true) ?: [];

        [$blocked, $newState] = ModSecAttackWatcher::readNew((string) ($this->option('log') ?: ModSecAttackWatcher::LOG_FILE), $state, (bool) $this->option('from-start'));
        if (! $dryRun) {
            Option::create_or_update_meta(self::STATE_OPTION, json_encode($newState));
        }

        $offenders = ModSecAttackWatcher::offenders($blocked, $threshold);
        $this->line(sprintf('%d blocked request(s) since the last run; %d IP(s) at %d or more.', count($blocked), count($offenders), $threshold));

        $alerts = collect();
        foreach ($offenders as $row) {
            $types = implode(', ', array_map(fn ($name, $n) => "{$name} ({$n})", array_keys($row['categories']), $row['categories'])) ?: 'not classified';
            $sites = implode(', ', array_keys($row['hosts'])) ?: 'unknown';
            $this->line("  {$row['ip']}: {$row['count']} blocked | {$types} | {$sites}");
            if ($dryRun) {
                continue;
            }

            $alert = AdminNotifier::raise(
                SystemAlert::TYPE_ATTACK,
                'attack:' . $row['ip'],
                "{$row['ip']} was blocked {$row['count']} times by the firewall",
                "The firewall (ModSecurity) blocked {$row['count']} requests from {$row['ip']} since the last check (about an hour).\n\n"
                    . "Attack types: {$types}\nSites targeted: {$sites}\nExamples:\n  " . implode("\n  ", $row['examples']) . "\n\n"
                    . "These requests were blocked. If it goes on, block the IP in your cloud firewall. "
                    . "Look the IP up on abuseipdb.com to see whether it is a known attacker.",
                ['ip' => $row['ip'], 'count' => $row['count'], 'categories' => $row['categories'], 'hosts' => $row['hosts']],
                null,
                24,
                false
            );
            if ($alert) {
                $alerts->push($alert);
            }
        }

        if ($alerts->isNotEmpty()) {
            $total = $alerts->sum(fn ($alert) => (int) ($alert->context['count'] ?? 0));
            AdminNotifier::email($alerts, sprintf('Attack blocked: %d IP(s), %d requests in the last hour', $alerts->count(), $total));
        }

        return self::SUCCESS;
    }
}
