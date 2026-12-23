<?php

namespace Tests\Support;

use App\Services\ScriptResult;
use App\Services\ScriptRunner;

/** Records what would run instead of running it. */
class FakeScriptRunner extends ScriptRunner
{
    /** @var list<array{script:string,options:array,secrets:array,environment:array,timeout:?float,sudo:bool}> */
    public array $runs = [];

    /** @var list<array{file:string,options:array}> */
    public array $background = [];

    /** @var array<string,ScriptResult|callable> result per script; success when missing */
    public array $results = [];

    public function run(
        string $script,
        array $options = [],
        array $secrets = [],
        array $environment = [],
        ?float $timeout = self::DEFAULT_TIMEOUT,
        bool $sudo = false,
    ): ScriptResult {
        $this->runs[] = compact('script', 'options', 'secrets', 'environment', 'timeout', 'sudo');
        $result       = $this->results[$script] ?? new ScriptResult();

        return is_callable($result) ? $result($options, $secrets) : $result;
    }

    public function runPhpInBackground(string $file, array $options): void
    {
        $this->background[] = compact('file', 'options');
    }

    /** The only run of $script. */
    public function only(string $script): array
    {
        $found = array_values(array_filter($this->runs, fn (array $run): bool => $run['script'] === $script));
        \PHPUnit\Framework\Assert::assertCount(1, $found, "{$script} should run exactly once.");

        return $found[0];
    }

    /** Scripts started, without the OPcache refresh every site change triggers. */
    public function scripts(): array
    {
        return array_values(array_diff(array_column($this->runs, 'script'), ['refresh_opcache.sh']));
    }
}
