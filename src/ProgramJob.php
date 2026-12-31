<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Transport\Deadline;
use LibTmux\Transport\ProgramExecution;

/**
 * A running or completed program on the terminal allocated for this execution.
 * Sending input after the program exits throws {@link \LibTmux\Exception\PaneDied}. Read its result with {@link self::wait()}.
 */
final readonly class ProgramJob
{
    /**
     * @internal
     * @param PaneTarget $pane The pane that runs the program. Use it to send input or read the screen.
     */
    public function __construct(public PaneTarget $pane, private ProgramExecution $execution) {}

    /**
     * Wait for this program's final screen and status. Repeated calls return the first verified result.
     *
     * @param Deadline $deadline When to stop waiting. The program keeps running.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws \LibTmux\Exception\Cancelled This wait was cancelled. Another waiter can still collect the result.
     * @throws \LibTmux\Exception\TimedOut Wait again with a new deadline.
     * @throws \LibTmux\Exception\ProgramClosed The job closed before its result was collected.
     * @throws \LibTmux\Exception\ProgramStatusUnavailable tmux could not attribute a status to this execution.
     * @throws \LibTmux\Exception\StaleReference A replacement occupies this pane. Take a fresh snapshot to inspect it.
     * @phpstan-impure
     */
    public function wait(Deadline $deadline, ?callable $cancelled = null): ProgramResult
    {
        return $this->execution->wait($deadline, $cancelled);
    }

    /**
     * Remove this job's private session when its terminal and topology still match.
     * tmux hangs up the terminal of a program that is still running. A program that ignores `SIGHUP` keeps running.
     *
     * @throws \LibTmux\Exception\TimedOut An outstanding operation still holds the terminal. Retry close after that operation settles.
     * @throws \LibTmux\Exception\StaleReference The pane, window links or session topology changed. Inspect the surviving session.
     */
    public function close(): void
    {
        $this->execution->remove();
    }
}
