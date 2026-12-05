<?php

declare(strict_types=1);

namespace LibTmux\Transport;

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
