<?php

namespace App\Listeners;

use App\Models\SystemAlert;
use App\Services\AdminNotifier;
use Illuminate\Auth\Events\Lockout;

/**
 * Pete Panel's login locks an IP out after 5 failed attempts in a minute
 * (LoginController); the admin hears about it once per IP every 6 hours.
 * Emails are capped at one per 15 minutes overall, so a botnet trying from many
 * IPs cannot flood the inbox or hold PHP workers on SMTP; every lockout is still
 * listed in Notifications.
 */
class AlertOnLoginLockout
{
    public function handle(Lockout $event): void
    {
        $request = $event->request;
        $ip      = (string) $request->ip();
        $login   = mb_substr((string) $request->input('email', $request->input('username', '')), 0, 100);

        $recentEmail = SystemAlert::query()
            ->where('type', SystemAlert::TYPE_LOGIN_LOCKOUT)
            ->where('emailed_at', '>=', now()->subMinutes(15))
            ->exists();

        AdminNotifier::raise(
            SystemAlert::TYPE_LOGIN_LOCKOUT,
            'login:' . $ip,
            "Too many failed logins to Pete Panel from {$ip}",
            "Pete Panel locked out {$ip} after repeated failed logins" . ($login !== '' ? " (tried as \"{$login}\")" : '') . ".\n\n"
                . "If it wasn't you or your team, someone is guessing passwords. Make sure every panel user has a strong password, "
                . "and block the IP in your cloud firewall if it keeps trying.",
            ['ip' => $ip, 'login' => $login, 'user_agent' => mb_substr((string) $request->userAgent(), 0, 200)],
            null,
            6,
            ! $recentEmail
        );
    }
}
