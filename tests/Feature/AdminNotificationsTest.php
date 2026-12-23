<?php

namespace Tests\Feature;

use App\Console\Commands\RenewSslCommand;
use App\Mail\SystemAlertMail;
use App\Models\Option;
use App\Models\Site;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\AdminNotifier;
use Carbon\Carbon;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Needs a migrated test database (DB_DATABASE of the .env used to run the tests).
 */
class AdminNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'SG.test-key-1234567890-abcd';

    protected function setUp(): void
    {
        parent::setUp();
        AdminNotifier::flush();
        Mail::fake();
    }

    private function configure(array $overrides = []): void
    {
        AdminNotifier::save(array_replace([
            'enabled'       => true,
            'to'            => 'admin@example.com, ops@example.com',
            'from_address'  => 'alerts@example.com',
            'smtp_password' => self::KEY,
            'panel_url'     => 'https://panel.example.com',
            'server_label'  => 'test server',
        ], $overrides));
    }

    public function test_settings_are_stored_encrypted_in_one_option(): void
    {
        $this->configure();

        $raw = Option::get_meta_value(AdminNotifier::OPTION);
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertStringNotContainsString('admin@example.com', $raw);

        AdminNotifier::flush();
        $settings = AdminNotifier::settings();
        $this->assertSame(self::KEY, $settings['smtp_password']);
        $this->assertSame('smtp.sendgrid.net', $settings['smtp_host']);
        $this->assertSame('apikey', $settings['smtp_username']);
        $this->assertSame(['admin@example.com', 'ops@example.com'], AdminNotifier::recipients());
        $this->assertSame('••••abcd', AdminNotifier::maskedPassword());
        $this->assertTrue(AdminNotifier::isConfigured());
    }

    public function test_an_alert_is_stored_emailed_once_and_repeats_wait_for_the_cooldown(): void
    {
        $this->configure();

        $alert = AdminNotifier::raise(SystemAlert::TYPE_SSL_RENEWAL, 'ssl:a.test', 'SSL renewal failed for a.test', 'body');
        $this->assertNotNull($alert);
        $this->assertNotNull($alert->fresh()->emailed_at);

        Mail::assertSent(SystemAlertMail::class, function (SystemAlertMail $mail) {
            return $mail->hasTo('admin@example.com') && $mail->hasTo('ops@example.com')
                && str_contains($mail->subjectLine, 'SSL renewal failed for a.test')
                && str_contains($mail->subjectLine, '(test server)')
                && $mail->panelUrl === 'https://panel.example.com';
        });
        Mail::assertSent(SystemAlertMail::class, 1);

        $this->assertNull(AdminNotifier::raise(SystemAlert::TYPE_SSL_RENEWAL, 'ssl:a.test', 'again', 'body', [], null, 20));
        Mail::assertSent(SystemAlertMail::class, 1);

        Carbon::setTestNow(now()->addHours(21));
        $this->assertNotNull(AdminNotifier::raise(SystemAlert::TYPE_SSL_RENEWAL, 'ssl:a.test', 'again', 'body', [], null, 20));
        Mail::assertSent(SystemAlertMail::class, 2);
        Carbon::setTestNow();

        $this->assertSame(2, AdminNotifier::resolve('ssl:a.test'));
        $this->assertSame(0, SystemAlert::query()->open()->where('fingerprint', 'ssl:a.test')->count());
    }

    public function test_nothing_is_emailed_when_off_unconfigured_or_the_type_is_unchecked(): void
    {
        $this->configure(['enabled' => false]);
        AdminNotifier::raise(SystemAlert::TYPE_ATTACK, 'attack:1', 't', 'b');

        $this->configure(['smtp_password' => '']);
        AdminNotifier::raise(SystemAlert::TYPE_ATTACK, 'attack:2', 't', 'b');

        $this->configure(['types' => ['attacks' => false]]);
        AdminNotifier::raise(SystemAlert::TYPE_ATTACK, 'attack:3', 't', 'b');
        AdminNotifier::raise(SystemAlert::TYPE_SSL_RENEWAL, 'ssl:b.test', 't', 'b'); // other types still go

        Mail::assertSent(SystemAlertMail::class, 1);
        $this->assertSame(4, SystemAlert::query()->whereIn('fingerprint', ['attack:1', 'attack:2', 'attack:3', 'ssl:b.test'])->count()); // all stored for the panel anyway
    }

    public function test_a_failed_renewal_alerts_with_the_expiry_and_a_renewal_clears_it(): void
    {
        $this->configure();
        $site = $this->site('expiring.test');

        RenewSslCommand::alertFailure($site, 'expiring.test', now()->addDays(12));
        $alert = SystemAlert::query()->where('fingerprint', 'ssl:expiring.test')->firstOrFail();
        $this->assertSame('SSL renewal failed for expiring.test', $alert->title);
        $this->assertStringContainsString('days left', $alert->body);
        $this->assertSame($site->id, $alert->site_id);

        RenewSslCommand::alertFailure($site, 'expiring.test', now()->subDay());
        $this->assertSame(1, SystemAlert::query()->where('fingerprint', 'ssl:expiring.test')->count()); // daily job, 20 h cooldown

        AdminNotifier::resolve(RenewSslCommand::alertFingerprint('EXPIRING.test'));
        $this->assertNotNull($alert->fresh()->resolved_at);
    }

    public function test_the_file_scan_alerts_new_findings_in_one_email_and_never_twice(): void
    {
        $this->configure();
        $root = sys_get_temp_dir() . '/pete-scan-' . bin2hex(random_bytes(4));
        mkdir("$root/site1/wp-content/uploads", 0777, true);
        file_put_contents("$root/site1/wp-config.php", '<?php // config');
        file_put_contents("$root/site1/wp-content/uploads/shell.php", '<?php eval($_POST["x"]);');
        file_put_contents("$root/site1/wp-content/uploads/a.php", '<?php echo 1;');
        Option::create_or_update_meta('app_root', $root);
        $site = $this->site('scan.test', 'site1');

        $this->assertSame(0, Artisan::call('security:scan-files', ['--site' => $site->id, '--no-core' => true]));
        $this->assertSame(2, SystemAlert::query()->where('type', SystemAlert::TYPE_FILE)->count());
        Mail::assertSent(SystemAlertMail::class, fn ($mail) => count($mail->alerts) === 2 && str_contains($mail->subjectLine, '2 suspicious file(s) on 1 site(s)'));

        // Same files: no new alert, even after clearing them.
        SystemAlert::query()->update(['resolved_at' => now()]);
        $this->assertSame(0, Artisan::call('security:scan-files', ['--site' => $site->id, '--no-core' => true, '--full' => true]));
        $this->assertSame(2, SystemAlert::query()->where('type', SystemAlert::TYPE_FILE)->count());

        // A changed file is a new finding.
        file_put_contents("$root/site1/wp-content/uploads/a.php", '<?php echo 2;');
        $this->assertSame(0, Artisan::call('security:scan-files', ['--site' => $site->id, '--no-core' => true]));
        $this->assertSame(3, SystemAlert::query()->where('type', SystemAlert::TYPE_FILE)->count());
        Mail::assertSent(SystemAlertMail::class, 2);

        exec('rm -rf ' . escapeshellarg($root));
    }

    public function test_the_attack_watch_reports_ips_over_the_threshold_once_a_day(): void
    {
        $this->configure(['attack_threshold' => 10]);
        $log    = tempnam(sys_get_temp_dir(), 'modsec');
        $denied = ['Warning. [id "942100"] [msg "SQL Injection"]', 'Access denied with code 403 (phase 2). [id "949110"]'];
        $line   = fn ($ip) => json_encode([
            'transaction' => ['remote_address' => $ip, 'time' => 'now'],
            'request'     => ['request_line' => "GET /?id=1' OR 1=1 HTTP/1.1", 'headers' => ['Host' => 'victim.test']],
            'audit_data'  => ['messages' => $denied],
        ]) . "\n";

        $this->assertSame(0, Artisan::call('security:watch-attacks', ['--log' => $log])); // first run: starts at the end

        file_put_contents($log, str_repeat($line('6.6.6.6'), 12) . str_repeat($line('7.7.7.7'), 3), FILE_APPEND);
        $this->assertSame(0, Artisan::call('security:watch-attacks', ['--log' => $log]));

        $alert = SystemAlert::query()->where('type', SystemAlert::TYPE_ATTACK)->sole();
        $this->assertSame('6.6.6.6 was blocked 12 times by the firewall', $alert->title);
        $this->assertStringContainsString('SQL injection (12)', $alert->body);
        $this->assertStringContainsString('victim.test', $alert->body);
        Mail::assertSent(SystemAlertMail::class, 1);

        file_put_contents($log, str_repeat($line('6.6.6.6'), 12), FILE_APPEND);
        $this->assertSame(0, Artisan::call('security:watch-attacks', ['--log' => $log]));
        $this->assertSame(1, SystemAlert::query()->where('type', SystemAlert::TYPE_ATTACK)->count());
        Mail::assertSent(SystemAlertMail::class, 1);

        unlink($log);
    }

    public function test_a_login_lockout_alerts_but_emails_at_most_every_15_minutes(): void
    {
        $this->configure();
        foreach (['1.1.1.1', '2.2.2.2', '1.1.1.1'] as $ip) {
            $request = Request::create('/login', 'POST', ['email' => 'admin@example.com'], [], [], ['REMOTE_ADDR' => $ip]);
            event(new Lockout($request));
        }

        $this->assertSame(2, SystemAlert::query()->where('type', SystemAlert::TYPE_LOGIN_LOCKOUT)->count());
        $this->assertSame(1, SystemAlert::query()->where('type', SystemAlert::TYPE_LOGIN_LOCKOUT)->whereNotNull('emailed_at')->count());
        Mail::assertSent(SystemAlertMail::class, 1);
    }

    public function test_guessing_passwords_on_the_real_login_raises_the_lockout_alert(): void
    {
        $this->configure();
        $this->user(true);

        for ($i = 0; $i < 6; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/login', [
                'email'         => 'victim@example.com',
                'password'      => 'wrong-' . $i,
                'form_start_ts' => time() - 10,
            ])->assertRedirect();
        }

        $alert = SystemAlert::query()->where('type', SystemAlert::TYPE_LOGIN_LOCKOUT)->sole();
        $this->assertSame('Too many failed logins to Pete Panel from 203.0.113.9', $alert->title);
        $this->assertStringContainsString('victim@example.com', $alert->body);
        Mail::assertSent(SystemAlertMail::class, 1);
    }

    public function test_the_page_saves_settings_keeps_the_key_and_is_admin_only(): void
    {
        $admin = $this->user(true);
        $this->configure();

        $this->actingAs($admin)->get('/admin/notifications')
            ->assertOk()
            ->assertSee('Email notifications')
            ->assertSee('••••abcd')
            ->assertDontSee(self::KEY);

        $this->actingAs($admin)->post('/admin/notifications', [
            'enabled'          => '1',
            'to'               => 'new@example.com',
            'from_address'     => 'alerts@example.com',
            'from_name'        => 'Pete',
            'smtp_host'        => 'smtp.sendgrid.net',
            'smtp_port'        => 587,
            'smtp_username'    => 'apikey',
            'smtp_password'    => '',
            'panel_url'        => 'https://panel.example.com',
            'types'            => ['ssl' => '1', 'files' => '1'],
            'attack_threshold' => 50,
        ])->assertRedirect('/admin/notifications');

        AdminNotifier::flush();
        $settings = AdminNotifier::settings();
        $this->assertSame(self::KEY, $settings['smtp_password']);
        $this->assertSame('new@example.com', $settings['to']);
        $this->assertSame(['ssl' => true, 'files' => true, 'attacks' => false, 'logins' => false], $settings['types']);
        $this->assertSame(50, $settings['attack_threshold']);

        $this->actingAs($admin)->post('/admin/notifications', [
            'to' => 'new@example.com', 'from_address' => 'alerts@example.com', 'smtp_host' => 'smtp.sendgrid.net',
            'smtp_port' => 587, 'smtp_username' => 'apikey', 'attack_threshold' => 20, 'action' => 'test',
        ])->assertRedirect('/admin/notifications')->assertSessionHas('notify_success');
        Mail::assertSent(SystemAlertMail::class, fn ($mail) => str_contains($mail->subjectLine, 'Test: Pete Panel notifications work'));

        $alert = AdminNotifier::raise(SystemAlert::TYPE_ATTACK, 'attack:9', 'Banner alert title', 'b');
        $this->actingAs($admin)->get('/sites')->assertSee('Banner alert title');
        $this->actingAs($admin)->post("/admin/notifications/{$alert->id}/resolve")->assertRedirect('/admin/notifications');
        $this->assertNotNull($alert->fresh()->resolved_at);

        $this->actingAs($this->user(false))->get('/admin/notifications')->assertRedirect(route('sites.index'));
        $this->actingAs($this->user(false))->post('/admin/notifications', ['to' => 'x@example.com'])->assertRedirect(route('sites.index'));
        $this->assertSame('new@example.com', AdminNotifier::settings()['to']);
    }

    private function site(string $url, string $name = 'testsite'): Site
    {
        $id = DB::table('sites')->insertGetId([
            'name' => $name, 'url' => $url, 'ssl' => 1, 'app_name' => 'WordPress',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Site::findOrFail($id);
    }

    private function user(bool $admin): User
    {
        return User::create([
            'name'     => $admin ? 'Admin' : 'User',
            'email'    => ($admin ? 'admin' : 'user') . bin2hex(random_bytes(3)) . '@example.com',
            'password' => bcrypt('secret-password'),
            'admin'    => $admin,
        ]);
    }
}
