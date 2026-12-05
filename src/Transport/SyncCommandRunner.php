<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\TransportFailure;

/** Runs direct argv commands synchronously. Native pipes drain separately from child exit. */
class SyncCommandRunner implements ScopedCommandRunner
{
    use ResolvesExecutables;

    /** @internal */
    public readonly ProcessScope $processes;

    final public function __construct()
    {
        $this->processes = new ProcessScope();
    }

    /** @internal */
    public function forHandle(): static
    {
        return new static();
    }

    /** @throws TransportFailure Inspect the dispatch state when a child could not start or complete its reply. */
    public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult {
        return $this->processes->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
    }
}
