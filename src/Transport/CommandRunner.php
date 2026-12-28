<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** How a {@link \LibTmux\Server} runs commands. Pass your own to use another event loop or to record commands. */
interface CommandRunner
{
    /**
     * Run one argv vector with a common deadline and separate stdout and stderr budgets.
     * Built-in runners inherit process variables. On the CLI, values in `$_ENV` take precedence.
     * Caller overrides take precedence over both. An override of `false` removes the variable.
     * The child may ignore part of stdin. Both built-ins still collect its reply.
     * A descendant holding a pipe past the drain limit causes a transport failure
     * with the observed exit code and signal.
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
