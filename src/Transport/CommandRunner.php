<?php

declare(strict_types=1);

namespace LibTmux\Transport;

interface CommandRunner
{
    /**
     * Run one argv vector with a common deadline and separate stdout and stderr budgets.
     *
     * @phpstan-impure
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     * @param (callable(): bool)|null $cancelled
     * @throws \LibTmux\Exception\TransportFailure Inspect the dispatch state before retrying a command that can have effects.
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
