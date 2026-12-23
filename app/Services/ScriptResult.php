<?php

namespace App\Services;

/** What a script run by ScriptRunner returned. Secret values are already masked in every text. */
final class ScriptResult
{
    /**
     * @param string $output      standard output
     * @param string $errorOutput standard error
     * @param string $combined    both, in the order they were printed
     */
    public function __construct(
        public readonly int $exitCode = 0,
        public readonly string $output = '',
        public readonly string $errorOutput = '',
        public readonly string $combined = '',
    ) {
    }

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    /** The last lines printed: usually the reason a script failed. */
    public function tail(int $lines = 6): string
    {
        $text = trim($this->errorOutput) !== '' ? $this->errorOutput : $this->output;

        return implode("\n", array_slice(preg_split('/\R/', trim($text)) ?: [], -$lines));
    }
}
