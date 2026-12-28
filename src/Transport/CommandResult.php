<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** What a finished command returned: its exit code, output, duration and any signal that ended it. */
final readonly class CommandResult
{
    /** @param non-empty-list<string> $argv */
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
