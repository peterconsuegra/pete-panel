<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\PanelTestCase;

/** The firewall report shows what attackers sent: it must reach the page as text. */
class SecurityReportTest extends PanelTestCase
{
    public function test_what_a_visitor_sends_is_shown_as_text(): void
    {
        $attack = '<svg/onload=alert(document.domain)>';
        $log    = $this->root . '/modsec_audit.log';
        File::put($log, json_encode([
            'transaction' => ['time' => '22/Oct/2026:10:57:05.159222 +0000', 'remote_address' => $attack, 'transaction_id' => $attack],
            'request'     => ['request_line' => "GET /{$attack} HTTP/1.1", 'headers' => ['User-Agent' => $attack, $attack => 'x'], 'body' => [$attack]],
            'response'    => ['status' => 403, 'headers' => ['X' => $attack], 'body' => $attack],
            'audit_data'  => ['error_messages' => ["{$attack} [id \"{$attack}\"] [msg \"{$attack}\"] [severity \"{$attack}\"] [file \"{$attack}\"]"]],
        ]) . "\n");

        $process = new Process(['./mod_sec_report', $log], base_path('mod_sec_report'));
        $html    = $process->mustRun()->getOutput();

        $this->assertStringContainsString('&lt;svg/onload=alert(document.domain)&gt;', $html);
        $this->assertStringNotContainsString('<svg/onload', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html, 'Escaped twice.');
    }

    public function test_the_report_is_served_apart_from_the_panel(): void
    {
        File::ensureDirectoryExists(storage_path('logs'));
        File::put(storage_path('logs/modsec-audit.html'), '<p>report</p>');

        $response = $this->actingAs($this->user(true))->get('/security/report')->assertOk()->assertSee('report');

        // Its scripts run (filters), but not as the panel: no session, no access to the page around it.
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('sandbox allow-scripts', $csp);
        $this->assertStringNotContainsString('allow-same-origin', $csp);
    }
}
