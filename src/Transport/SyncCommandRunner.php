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

    /** Create a runner. You can pass the same one to several servers. */
    final public function __construct()
    {
        $this->processes = new ProcessScope();
    }

    /** @internal */
    public function forHandle(): static
    {
        return new static();
    }

    /**
     * Run one command and block until it ends. {@link CommandRunner::run()} describes the arguments.
     *
     * @throws TransportFailure Inspect the dispatch state when a child could not start or complete its reply.
     */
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
