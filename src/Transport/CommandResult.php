<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** What a finished command returned: its exit code, output, duration and any signal that ended it. */
final readonly class CommandResult
{
    /**
     * Return this from your own {@link CommandRunner} when the command has ended.
     *
     * @param non-empty-list<string> $argv The program and its arguments.
     * @param int $exitCode The exit code. The built-in runners report 128 plus the signal number after a signal.
     * @param string $stdout The standard output. Only its last bytes when `OutputPolicy::$onStdout` received it.
     * @param string $stderr The standard error. Only its last bytes when `OutputPolicy::$onStderr` received it.
     * @param float $durationSeconds The time from the call to the result, in seconds.
     * @param ?int $terminationSignal The number of the signal that ended the process, or null when it exited.
     * @param DispatchState $dispatch How far the command got. The server treats all but `Replied` as a lost reply.
     */
    public function __construct(
        public array $argv,
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public float $durationSeconds,
        public ?int $terminationSignal = null,
        public DispatchState $dispatch = DispatchState::Replied,
    ) {}
}
