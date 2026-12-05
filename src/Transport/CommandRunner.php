<?php

declare(strict_types=1);

namespace LibTmux\Transport;

interface CommandRunner
{
    /**
     * @phpstan-impure
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     * @param (callable(): bool)|null $cancelled
     */
    public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult;
}
