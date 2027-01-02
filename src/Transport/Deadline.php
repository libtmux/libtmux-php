<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\TimedOut;

/**
 * The time by which an operation and every command it sends must finish.
 *
 * Leave time for the hooks that are set on the server. On tmux 3.5 through 3.7c, the whole daemon ends if a deadline or a
 * cancellation ends any command that waits for a `run-shell` of a hook, and that `run-shell` then prints something or fails.
 */
final readonly class Deadline
{
    private function __construct(private float $expiresAt) {}

    /**
     * Create a monotonic deadline from a finite, nonnegative duration.
     *
     * @param float $seconds The time from now, in seconds.
     * @throws InvalidArgumentException The duration is negative, infinite or not a number.
     */
    public static function afterSeconds(float $seconds): self
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('A deadline requires a finite, nonnegative duration.');
        }

        return new self(hrtime(true) / 1_000_000_000 + $seconds);
    }

    /** Return the seconds that are left, or 0.0 after the deadline. */
    public function remainingSeconds(): float
    {
        return max(0.0, $this->expiresAt - hrtime(true) / 1_000_000_000);
    }

    /**
     * Check cancellation and remaining time at the given dispatch state.
     *
     * @param (callable(): bool)|null $cancelled Return true to cancel.
     * @param DispatchState $dispatch How far the command got, which the exception reports.
     * @throws CancelledBeforeDispatch The caller cancelled before dispatch.
     * @throws Cancelled A command may already have started. Inspect its dispatch state.
     * @throws TimedOut The deadline expired. Inspect the dispatch state before repeating effects.
     */
    public function check(?callable $cancelled = null, DispatchState $dispatch = DispatchState::NotStarted): void
    {
        if ($cancelled !== null && ProcessScope::ask($cancelled, $dispatch)) {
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
