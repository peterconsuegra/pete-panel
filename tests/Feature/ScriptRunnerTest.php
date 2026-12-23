<?php

namespace Tests\Feature;

use App\Services\ScriptRunner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Runs a real script, to prove what reaches it and what reaches the log. */
class ScriptRunnerTest extends TestCase
{
    private string $script = 'zz-test-runner.sh';

    protected function tearDown(): void
    {
        File::delete(base_path('scripts/' . $this->script));
        parent::tearDown();
    }

    private function script(string $body): void
    {
        File::put(base_path('scripts/' . $this->script), "#!/bin/bash\n" . $body);
        chmod(base_path('scripts/' . $this->script), 0755);
    }

    public function test_a_value_reaches_the_script_as_text(): void
    {
        $this->script('printf "[%s]" "$@"');
        $value = 'a b; touch /tmp/x $(id) `id` "q" \'s\' $HOME';

        $result = app(ScriptRunner::class)->run($this->script, ['-n' => $value, '-e' => null]);

        $this->assertSame("[-n][{$value}][-e][]", $result->output);
    }

    public function test_a_secret_is_only_in_the_environment_and_masked_in_output_and_log(): void
    {
        $this->script('echo "got ${#PETE_SECRET} characters: $PETE_SECRET"; tr "\0" " " < /proc/$$/cmdline; echo "err $PETE_SECRET" >&2; exit 3');
        $this->setDebug('active');
        $lines = [];
        Log::listen(function ($event) use (&$lines): void {
            $lines[] = $event->message . json_encode($event->context);
        });

        $result = app(ScriptRunner::class)->run($this->script, ['-n' => 'site'], ['PETE_SECRET' => 'hunter2-hunter2']);
        $this->setDebug('inactive');

        $this->assertSame(3, $result->exitCode);
        $this->assertStringContainsString('got 15 characters: ********', $result->output);
        $this->assertStringContainsString('-n site', $result->output, 'The process list line was not read.');
        $this->assertNotEmpty($lines);
        $this->assertStringNotContainsString('hunter2', $result->output . $result->errorOutput . $result->combined . implode('', $lines));
    }

    public function test_a_script_that_hangs_is_stopped(): void
    {
        $this->script('echo started; sleep 30');

        $result = app(ScriptRunner::class)->run($this->script, timeout: 1);

        $this->assertSame(124, $result->exitCode);
        $this->assertStringContainsString('started', $result->output);
        $this->assertStringContainsString('Stopped after 1 seconds', $result->tail());
    }

    public function test_a_missing_script_is_a_failure(): void
    {
        $this->assertFalse(app(ScriptRunner::class)->run('zz-does-not-exist.sh')->successful());
    }

    public function test_a_background_job_gets_its_values_as_text_and_does_not_block(): void
    {
        $out  = sys_get_temp_dir() . '/pete-bg-' . bin2hex(random_bytes(4));
        $file = 'storage/framework/testing/zz-job.php';
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), "<?php sleep(1); file_put_contents('{$out}', json_encode(array_slice(\$argv, 1)));");
        $start = microtime(true);

        app(ScriptRunner::class)->runPhpInBackground($file, ['label' => 'x; id $(id)', 'user' => 7]);

        $this->assertLessThan(0.9, microtime(true) - $start);
        for ($i = 0; $i < 50 && ! is_file($out); $i++) {
            usleep(100_000);
        }
        $this->assertSame(['--label=x; id $(id)', '--user=7'], json_decode((string) @file_get_contents($out), true));
        File::delete([$out, base_path($file)]);
    }

    private function setDebug(string $value): void
    {
        $_ENV['PETE_DEBUG'] = $_SERVER['PETE_DEBUG'] = $value;
        putenv('PETE_DEBUG=' . $value);
    }
}
