<?php

namespace Tests\Unit;

use App\Services\ModSecAttackWatcher;
use App\Services\SuspiciousFileScanner;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

class SecurityAlertsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pete-sec-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/wp-content/uploads/2026/12', 0777, true);
        mkdir($this->dir . '/wp-content/plugins/good', 0777, true);
        mkdir($this->dir . '/wp-content/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function test_web_shell_signatures_match_and_normal_code_does_not(): void
    {
        $shells = [
            '<?php eval(base64_decode("ZWNobyAxOw=="));',
            '<?php @eval( gzinflate( base64_decode($x) ) );',
            '<?php eval($_POST["c"]);',
            '<?php assert(stripslashes($_REQUEST["x"]));',
            '<?php system($_GET["cmd"]);',
            '<?php $_GET["f"]($_GET["a"]);',
            '<?php /* FilesMan */ $auth_pass = "";',
            "<?php @include \"\\057h\\157m\\145/\\165s\\145r/.x.ico\";",
            '<?php include "wp-content/uploads/favicon_31a.ico";',
        ];
        foreach ($shells as $code) {
            $this->assertNotNull(SuspiciousFileScanner::signature($code), $code);
        }

        $normal = [
            '<?php $data = base64_decode($opts["logo"]); echo esc_html($data);',
            '<?php $x = sanitize_text_field($_POST["name"]); update_option("n", $x);',
            '<?php if ( isset( $_GET["page"] ) ) { require __DIR__ . "/admin.php"; }',
            '<?php wp_enqueue_script("app", plugins_url("app.js", __FILE__));',
            '<?php $cmd = escapeshellarg($file); exec("convert $cmd out.png");',
            '<?php include get_template_directory() . "/parts/header.php";',
        ];
        foreach ($normal as $code) {
            $this->assertNull(SuspiciousFileScanner::signature($code), $code);
        }
    }

    public function test_silence_is_golden_stubs_are_harmless_but_code_is_not(): void
    {
        $stub = $this->dir . '/stub.php';
        file_put_contents($stub, "<?php\n// Silence is golden.\n");
        $this->assertTrue(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, "<?php /* nothing */ ?>");
        $this->assertTrue(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, '<?php' . "\n" . 'header( $_SERVER[\'SERVER_PROTOCOL\'] . \' 404 Not Found\' );' . "\n" . 'header( \'Status: 404 Not Found\' );' . "\n"); // WPForms
        $this->assertTrue(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, "<?php http_response_code(403); exit;");
        $this->assertTrue(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, "<?php echo 1;");
        $this->assertFalse(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, '<?php header("X: 1"); eval($_POST["a"]);');
        $this->assertFalse(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));

        file_put_contents($stub, '<?php header("Location: " . $_GET["u"]);');
        $this->assertFalse(SuspiciousFileScanner::isHarmlessStub(new SplFileInfo($stub)));
    }

    public function test_scan_reports_php_in_uploads_handlers_and_shells_only_once_each(): void
    {
        $d = $this->dir;
        file_put_contents("$d/wp-content/uploads/2026/12/photo.jpg", 'JPEG');
        file_put_contents("$d/wp-content/uploads/index.php", "<?php // Silence is golden");
        file_put_contents("$d/wp-content/uploads/2026/12/x.php", "<?php echo 'hi';");
        file_put_contents("$d/wp-content/uploads/2026/12/y.PHTML", "<?php echo 'hi';");
        file_put_contents("$d/wp-content/uploads/.htaccess", "AddHandler application/x-httpd-php .jpg\n");
        file_put_contents("$d/wp-content/plugins/good/good.php", "<?php echo esc_html('ok');");
        file_put_contents("$d/wp-content/plugins/good/bad.php", '<?php eval($_POST["z"]);');
        file_put_contents("$d/wp-content/cache/cached.php", '<?php eval($_POST["z"]);'); // skipped dir
        mkdir("$d/wp-content/uploads/cache/wpml/twig/ab", 0777, true);
        file_put_contents("$d/wp-content/uploads/cache/wpml/twig/ab/ok.php", '<?php class __TwigTemplate_ab extends Twig_Template {}');
        file_put_contents("$d/wp-content/uploads/cache/wpml/twig/ab/bad.php", '<?php eval(base64_decode("eA=="));');

        $found = SuspiciousFileScanner::scan($d, null, false);
        $byPath = array_column($found, 'kind', 'path');
        ksort($byPath);

        $this->assertSame([
            'wp-content/plugins/good/bad.php'     => 'signature',
            'wp-content/uploads/.htaccess'        => 'htaccess_handler',
            'wp-content/uploads/2026/12/x.php'    => 'php_in_uploads',
            'wp-content/uploads/2026/12/y.PHTML'  => 'php_in_uploads',
            'wp-content/uploads/cache/wpml/twig/ab/bad.php' => 'signature', // cache: only web-shell code counts
        ], $byPath);
    }

    public function test_incremental_scan_only_reads_changed_php_but_always_lists_uploads_php(): void
    {
        $d = $this->dir;
        file_put_contents("$d/wp-content/plugins/good/old.php", '<?php eval($_POST["z"]);');
        file_put_contents("$d/wp-content/uploads/2026/12/x.php", "<?php echo 'hi';");
        touch("$d/wp-content/plugins/good/old.php", time() - 7200);

        // ctime is "now" on any fresh file, so a "since" in the future stands for "unchanged".
        $found = array_column(SuspiciousFileScanner::scan($d, time() + 60, false), 'kind', 'path');
        $this->assertSame(['wp-content/uploads/2026/12/x.php' => 'php_in_uploads'], $found);
    }

    public function test_checksum_output_is_parsed(): void
    {
        $out = "Warning: File doesn't verify against checksum: wp-includes/load.php\n"
            . "Warning: File should not exist: wp-admin/css/x.php\n"
            . "Error: WordPress installation doesn't verify against checksums.\n";

        $this->assertSame([
            ['path' => 'wp-includes/load.php', 'kind' => 'core_modified', 'detail' => 'WordPress core file differs from the official version'],
            ['path' => 'wp-admin/css/x.php', 'kind' => 'core_extra', 'detail' => 'File inside wp-admin/wp-includes that WordPress core does not have'],
        ], SuspiciousFileScanner::parseChecksumOutput($out));
        $this->assertSame([], SuspiciousFileScanner::parseChecksumOutput("Success: WordPress installation verifies against checksums.\n"));
    }

    private function auditLine(string $ip, int $status, array $messages, string $host = 'shop.test', string $line = 'GET / HTTP/1.1'): string
    {
        return json_encode([
            'transaction' => ['time' => '04/Dec/2026:08:38:52 +0000', 'remote_address' => $ip],
            'request'     => ['request_line' => $line, 'headers' => ['Host' => $host]],
            'response'    => ['status' => $status],
            'audit_data'  => ['messages' => $messages],
        ]) . "\n";
    }

    public function test_only_denied_requests_count_and_get_attack_types(): void
    {
        $denied = [
            'Warning. Matched phrase [id "942100"] [msg "SQL Injection Attack"]',
            'Access denied with code 403 (phase 2). [id "949110"] [msg "Inbound Anomaly Score Exceeded"]',
        ];
        $entry = ModSecAttackWatcher::parseEntry(json_decode($this->auditLine('1.2.3.4', 403, $denied), true));
        $this->assertSame('1.2.3.4', $entry['ip']);
        $this->assertSame('shop.test', $entry['host']);
        $this->assertSame(['SQL injection'], $entry['categories']);

        $warning = ['Warning. Matched phrase [id "942100"]'];
        $this->assertNull(ModSecAttackWatcher::parseEntry(json_decode($this->auditLine('1.2.3.4', 200, $warning), true)));
        $this->assertNull(ModSecAttackWatcher::parseEntry('not json'));
    }

    public function test_log_is_read_incrementally_and_offenders_need_the_threshold(): void
    {
        $log    = $this->dir . '/modsec_audit.log';
        $denied = ['Warning. [id "932160"] [msg "Remote Command Execution"]', 'Access denied with code 403 (phase 2). [id "949110"]'];
        file_put_contents($log, $this->auditLine('9.9.9.9', 403, $denied));

        // First run starts at the end: old history never alerts.
        [$blocked, $state] = ModSecAttackWatcher::readNew($log, []);
        $this->assertSame([], $blocked);
        $this->assertSame(filesize($log), $state['offset']);

        $new = '';
        for ($i = 0; $i < 25; $i++) {
            $new .= $this->auditLine('5.6.7.8', 403, $denied, 'a.test', "GET /?x={$i} HTTP/1.1");
        }
        for ($i = 0; $i < 3; $i++) {
            $new .= $this->auditLine('7.7.7.7', 403, $denied);
        }
        $new .= $this->auditLine('5.6.7.8', 200, ['Warning. [id "920350"]']);
        file_put_contents($log, $new, FILE_APPEND);
        file_put_contents($log, '{"partial":', FILE_APPEND); // still being written

        [$blocked, $state2] = ModSecAttackWatcher::readNew($log, $state);
        $this->assertCount(28, $blocked);
        $this->assertSame(filesize($log) - strlen('{"partial":'), $state2['offset']);

        $offenders = ModSecAttackWatcher::offenders($blocked, 20);
        $this->assertCount(1, $offenders);
        $this->assertSame('5.6.7.8', $offenders[0]['ip']);
        $this->assertSame(25, $offenders[0]['count']);
        $this->assertSame(['Remote command execution' => 25], $offenders[0]['categories']);
        $this->assertSame(['a.test' => 25], $offenders[0]['hosts']);
        $this->assertCount(5, $offenders[0]['examples']);

        // Nothing new: nothing read.
        [$blocked3] = ModSecAttackWatcher::readNew($log, $state2);
        $this->assertSame([], $blocked3);

        // Rotation (new inode): the new file is read from its start.
        unlink($log);
        file_put_contents($log, $this->auditLine('8.8.8.8', 403, $denied));
        [$blocked4] = ModSecAttackWatcher::readNew($log, ['inode' => -1, 'offset' => 999999]);
        $this->assertCount(1, $blocked4);
    }
}
