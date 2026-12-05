<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\TimedOut;

final readonly class Deadline
{
    private function __construct(private float $expiresAt) {}

    public static function afterSeconds(float $seconds): self
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('A deadline requires a finite, nonnegative duration.');
        }

        return new self(hrtime(true) / 1_000_000_000 + $seconds);
    }

    public function remainingSeconds(): float
    {
        return max(0.0, $this->expiresAt - hrtime(true) / 1_000_000_000);
    }

    /** @param (callable(): bool)|null $cancelled */
    public function check(?callable $cancelled = null, DispatchState $dispatch = DispatchState::NotStarted): void
    {
        if ($cancelled !== null && $cancelled()) {
            if ($dispatch === DispatchState::NotStarted) {
                throw new CancelledBeforeDispatch('The operation was cancelled before dispatch.');
            }
            throw new Cancelled('The operation was cancelled after dispatch.', $dispatch);
        }
        if ($this->remainingSeconds() <= 0) {
            throw new TimedOut('The operation exceeded its deadline.', $dispatch);
        }
    }
}
