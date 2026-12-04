<?php

namespace App\Services;

use App\Mail\SystemAlertMail;
use App\Models\Option;
use App\Models\SystemAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Critical system notifications: every alert is stored (system_alerts, shown in the
 * panel) and, when Notifications are set up, emailed to the admin through an SMTP
 * server (SendGrid by default: smtp.sendgrid.net:587, user "apikey", password = API key).
 *
 * The settings live in ONE option, notify_settings, encrypted with APP_KEY: the
 * system variables page lists every option, and the API key must never show there.
 */
class AdminNotifier
{
    public const OPTION = 'notify_settings';
    public const MAILER = 'pete_notify';

    public const DEFAULTS = [
        'enabled'          => false,
        'to'               => '',
        'from_address'     => '',
        'from_name'        => 'Pete Panel',
        'smtp_host'        => 'smtp.sendgrid.net',
        'smtp_port'        => 587,
        'smtp_username'    => 'apikey',
        'smtp_password'    => '',
        'panel_url'        => '',
        'server_label'     => '',
        'types'            => ['ssl' => true, 'files' => true, 'attacks' => true, 'logins' => true],
        'attack_threshold' => 20,
    ];

    /** @var array<string,mixed>|null */
    private static ?array $settings = null;

    /** @return array<string,mixed> */
    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }

        $stored = [];
        $raw    = (string) Option::get_meta_value(self::OPTION);
        if ($raw !== '') {
            try {
                $stored = json_decode(Crypt::decryptString($raw), true) ?: [];
            } catch (Throwable $e) {
                Log::warning('Notification settings cannot be read (APP_KEY changed?): set them again in Notifications.');
            }
        }

        $settings          = array_replace(self::DEFAULTS, $stored);
        $settings['types'] = array_replace(self::DEFAULTS['types'], (array) ($stored['types'] ?? []));

        return self::$settings = $settings;
    }

    /** @param array<string,mixed> $settings */
    public static function save(array $settings): void
    {
        $settings          = array_replace(self::DEFAULTS, $settings);
        $settings['types'] = array_replace(self::DEFAULTS['types'], (array) $settings['types']);

        Option::create_or_update_meta(self::OPTION, Crypt::encryptString(json_encode($settings)));
        self::$settings = null;
    }

    /** @return list<string> */
    public static function recipients(?array $settings = null): array
    {
        $settings = $settings ?? self::settings();

        return array_values(array_filter(
            array_map('trim', preg_split('/[,;\s]+/', (string) $settings['to']) ?: []),
            fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        ));
    }

    /** Everything needed to send: recipients, a sender and the SMTP password. */
    public static function isConfigured(?array $settings = null): bool
    {
        $settings = $settings ?? self::settings();

        return self::recipients($settings) !== []
            && filter_var($settings['from_address'], FILTER_VALIDATE_EMAIL) !== false
            && trim((string) $settings['smtp_host']) !== ''
            && (string) $settings['smtp_password'] !== '';
    }

    public static function emailsOn(string $type, ?array $settings = null): bool
    {
        $settings = $settings ?? self::settings();
        $key      = SystemAlert::TYPES[$type]['setting'] ?? null;

        return $settings['enabled']
            && self::isConfigured($settings)
            && ($key === null || ! empty($settings['types'][$key]));
    }

    /**
     * Records a critical event and emails it. A repeat of the same event (same
     * fingerprint) within $cooldownHours of the last one is neither stored nor sent
     * again, so a daily job re-sends at most once a day.
     *
     * @param array<string,mixed> $context
     */
    public static function raise(
        string $type,
        string $fingerprint,
        string $title,
        string $body,
        array $context = [],
        ?int $siteId = null,
        int $cooldownHours = 24,
        bool $email = true
    ): ?SystemAlert {
        try {
            $recent = SystemAlert::query()
                ->where('fingerprint', $fingerprint)
                ->where('created_at', '>=', now()->subHours($cooldownHours))
                ->exists();
            if ($recent) {
                return null;
            }

            $alert = SystemAlert::create([
                'type'        => $type,
                'severity'    => 'critical',
                'fingerprint' => $fingerprint,
                'title'       => $title,
                'body'        => $body,
                'context'     => $context ?: null,
                'site_id'     => $siteId,
            ]);
        } catch (Throwable $e) {
            // An alert must never break the job that raised it.
            Log::error('System alert could not be stored.', ['type' => $type, 'title' => $title, 'error' => $e->getMessage()]);
            return null;
        }

        Log::warning('System alert: ' . $title, ['type' => $type, 'fingerprint' => $fingerprint]);

        if ($email) {
            self::email(collect([$alert]), $title);
        }

        return $alert;
    }

    /**
     * One email for several alerts of the same run (a file scan, an hour of attacks).
     *
     * @param Collection<int,SystemAlert> $alerts
     */
    public static function email(Collection $alerts, string $subject): bool
    {
        $alerts = $alerts->filter();
        if ($alerts->isEmpty()) {
            return false;
        }

        $type = $alerts->first()->type;
        if (! self::emailsOn($type)) {
            return false;
        }

        $error   = self::send(self::recipients(), $subject, $alerts->all());
        $changes = $error === null
            ? ['emailed_at' => now(), 'email_error' => null]
            : ['email_error' => mb_substr($error, 0, 1000)];

        SystemAlert::query()->whereKey($alerts->pluck('id'))->update($changes);
        $alerts->each(fn (SystemAlert $alert) => $alert->forceFill($changes)->syncOriginal());

        return $error === null;
    }

    /** Clears the open alerts of an event that is fine again (e.g. a renewed certificate). */
    public static function resolve(string $fingerprint): int
    {
        try {
            return SystemAlert::query()->open()->where('fingerprint', $fingerprint)->update(['resolved_at' => now()]);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Sends a test email with the given settings (the saved ones by default).
     * Returns null when the SMTP server accepted it, else the error.
     *
     * @param array<string,mixed>|null $settings
     */
    public static function sendTest(?array $settings = null): ?string
    {
        $settings = $settings ?? self::settings();
        if (! self::isConfigured($settings)) {
            return 'Fill in the recipient, the sender address and the API key first.';
        }

        $alert = new SystemAlert([
            'type'  => SystemAlert::TYPE_TEST,
            'title' => 'Pete Panel notifications work',
            'body'  => "This is a test from Pete Panel. Critical alerts (failed SSL renewals, suspicious files, attacks, panel login lockouts) will reach this address.",
        ]);
        $alert->created_at = now();

        return self::send(self::recipients($settings), 'Test: Pete Panel notifications work', [$alert], $settings);
    }

    /**
     * @param list<string>       $to
     * @param list<SystemAlert>  $alerts
     * @param array<string,mixed>|null $settings
     */
    private static function send(array $to, string $subject, array $alerts, ?array $settings = null): ?string
    {
        $settings = $settings ?? self::settings();
        $server   = self::serverLabel($settings);

        return self::sendMailable($to, new SystemAlertMail(
            "[Pete Panel] {$subject}" . ($server !== '' ? " ({$server})" : ''),
            $alerts,
            $server,
            rtrim((string) $settings['panel_url'], '/'),
            (string) $settings['from_address'],
            (string) $settings['from_name']
        ), $settings);
    }

    /**
     * The SMTP server is filled in (host, sender, API key), whatever the alert
     * switch says: two-factor email codes only need this.
     */
    public static function smtpReady(?array $settings = null): bool
    {
        $settings = $settings ?? self::settings();

        return filter_var($settings['from_address'], FILTER_VALIDATE_EMAIL) !== false
            && trim((string) $settings['smtp_host']) !== ''
            && (string) $settings['smtp_password'] !== '';
    }

    /**
     * Sends any mailable through the Notifications SMTP server. Returns null when the
     * server accepted it, else the error (never containing the password).
     *
     * @param list<string> $to
     * @param array<string,mixed>|null $settings
     */
    public static function sendMailable(array $to, \Illuminate\Mail\Mailable $mail, ?array $settings = null): ?string
    {
        $settings = $settings ?? self::settings();

        config([
            'mail.mailers.' . self::MAILER => [
                'transport'  => 'smtp',
                'host'       => trim((string) $settings['smtp_host']),
                'port'       => (int) $settings['smtp_port'],
                'encryption' => (int) $settings['smtp_port'] === 465 ? 'ssl' : 'tls',
                'username'   => trim((string) $settings['smtp_username']),
                'password'   => (string) $settings['smtp_password'],
                'timeout'    => 15,
            ],
        ]);
        app('mail.manager')->purge(self::MAILER);

        try {
            Mail::mailer(self::MAILER)->to($to)->send($mail);
        } catch (Throwable $e) {
            // The message can carry the SMTP reply, never the password.
            $password = (string) $settings['smtp_password'];
            $message  = $password !== '' ? str_replace($password, '***', $e->getMessage()) : $e->getMessage();
            Log::error('Notification email failed: ' . $message);
            return $message;
        }

        return null;
    }

    public static function serverLabel(?array $settings = null): string
    {
        $settings = $settings ?? self::settings();
        $label    = trim((string) $settings['server_label']);
        if ($label !== '') {
            return $label;
        }

        return (string) (parse_url((string) $settings['panel_url'], PHP_URL_HOST) ?: '');
    }

    /** "SG.abc…wxyz" → "••••wxyz", for showing a saved key without revealing it. */
    public static function maskedPassword(?array $settings = null): string
    {
        $password = (string) ($settings ?? self::settings())['smtp_password'];

        return $password === '' ? '' : '••••' . mb_substr($password, -4);
    }

    /** For tests and long-running processes. */
    public static function flush(): void
    {
        self::$settings = null;
    }
}
