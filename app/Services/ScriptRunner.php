<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the scripts in scripts/ and Pete's background jobs. Use it instead of shell_exec().
 *
 * - Arguments are an array and never pass through a shell, so a value cannot become a command.
 * - Secrets go in $secrets: the script gets them as environment variables. Arguments are visible
 *   in the process list and in the debug log; $secrets are in neither, and are masked in the output.
 *
 * Resolve it with app(ScriptRunner::class) so tests can replace it (Tests\Support\FakeScriptRunner).
 */
class ScriptRunner
{
    /** Seconds a script may run unless the caller says otherwise (null = no limit). */
    public const DEFAULT_TIMEOUT = 300;

    private const MASK = '********';

    /** Variables of the web request that PHP-FPM mixes into the environment: never for a script. */
    private const REQUEST_VARIABLES = '/^(HTTP_|ORIG_|REDIRECT_|REMOTE_|REQUEST_|SERVER_|SCRIPT_|PHP_AUTH_|CONTENT_|CONTEXT_|DOCUMENT_|PATH_INFO$|PATH_TRANSLATED$|PHP_SELF$|QUERY_STRING$|GATEWAY_INTERFACE$|AUTH_TYPE$|HTTPS$)/';

    /**
     * Run scripts/$script and wait for it.
     *
     * @param array<string,scalar|null> $options     e.g. ['-n' => 'mysitecom']
     * @param array<string,string>      $secrets     environment variables, masked in output
     * @param array<string,string>      $environment other environment variables
     */
    public function run(
        string $script,
        array $options = [],
        array $secrets = [],
        array $environment = [],
        ?float $timeout = self::DEFAULT_TIMEOUT,
        bool $sudo = false,
    ): ScriptResult {
        $path    = base_path('scripts/' . $script);
        $command = $sudo ? ['sudo', './' . basename($path)] : ['./' . basename($path)];

        foreach ($options as $flag => $value) {
            $command[] = (string) $flag;
            $command[] = (string) $value;
        }

        $combined = '';
        $error    = '';

        try {
            $process = new Process($command, dirname($path), $this->environment($secrets + $environment), null, $timeout);
            $process->run(function (string $type, string $chunk) use (&$combined): void {
                $combined .= $chunk;
            });
            $code = $process->getExitCode() ?? 1;
        } catch (ProcessTimedOutException $e) {
            $code  = 124;
            $error = "Stopped after {$timeout} seconds.";
        } catch (Throwable $e) {
            $code  = 127;
            $error = 'Could not start: ' . $e->getMessage();
        }

        $output = isset($process) && $process->isStarted() ? $process->getOutput() : '';
        $stderr = isset($process) && $process->isStarted() ? $process->getErrorOutput() : '';
        if ($error !== '') {
            $stderr   .= $error . "\n";
            $combined .= $error . "\n";
        }

        $mask   = fn (string $text): string => $this->mask($text, $secrets);
        $result = new ScriptResult($code, $mask($output), $mask($stderr), $mask($combined));

        $this->log($script, $command, $result, $mask);

        return $result;
    }

    /**
     * Start a PHP file of the panel in the background and return at once.
     *
     * @param array<string,scalar|null> $options passed as --name=value
     */
    public function runPhpInBackground(string $file, array $options): void
    {
        $command = [(new ExecutableFinder())->find('php', 'php'), base_path($file)];
        foreach ($options as $name => $value) {
            $command[] = '--' . $name . '=' . $value;
        }

        // sh only detaches: the command reaches it as separate arguments ("$@"), not as text.
        $process = new Process(
            array_merge(['sh', '-c', 'nohup "$@" > /dev/null 2>&1 &', 'sh'], $command),
            base_path(),
            $this->environment([]),
            null,
            30
        );
        $process->disableOutput();
        $process->mustRun();
    }

    /** @return array<string,string|false> false removes a variable from the child */
    private function environment(array $extra): array
    {
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            return $extra;
        }

        foreach (array_keys(getenv() + $_ENV) as $name) {
            if (preg_match(self::REQUEST_VARIABLES, (string) $name)) {
                $extra[$name] = $extra[$name] ?? false;
            }
        }

        return $extra;
    }

    private function mask(string $text, array $secrets): string
    {
        $values = array_filter(array_map('strval', array_values($secrets)), fn (string $v): bool => strlen($v) >= 4);
        usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $values === [] ? $text : str_replace($values, self::MASK, $text);
    }

    private function log(string $script, array $command, ScriptResult $result, callable $mask): void
    {
        if (env('PETE_DEBUG') === 'active') {
            Log::info("script {$script}", [
                'command'   => $mask(implode(' ', $command)),
                'exit_code' => $result->exitCode,
                'output'    => $result->combined,
            ]);
        }

        if (! $result->successful()) {
            Log::warning("script {$script} failed", ['exit_code' => $result->exitCode, 'error' => $result->tail()]);
        }
    }
}
