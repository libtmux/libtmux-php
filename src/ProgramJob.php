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
     * On every tmux release that runs a program here, 3.6 through 3.8, the screen can lack the end of the output of a program that exits
     * right after writing it. It happens more often before 3.7. The exit code and signal are exact.
     * tmux {@link https://github.com/tmux/tmux/blob/3.6/server-fn.c#L320-L329 closes the terminal} when it collects the program.
     * Through 3.6b it {@link https://github.com/tmux/tmux/blob/3.6b/window.c#L370-L384 looks for unread bytes first only on a piped pane}.
     * From 3.7 it {@link https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384 looks on every pane}, and the end can still be missing.
     *
     * From 3.7 tmux can also hold the pane open after the program has gone, when output was unread at the exit. By then it has
     * {@link https://github.com/tmux/tmux/blob/3.8/server.c#L498-L503 recorded the program's status}. The wait returns that status,
     * and the screen once it stops changing.
     *
     * @param Deadline $deadline When to stop waiting. The program keeps running.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws \LibTmux\Exception\Cancelled This wait was cancelled. Another waiter can still collect the result.
     * @throws \LibTmux\Exception\TimedOut Wait again with a new deadline.
     * @throws \LibTmux\Exception\ProgramClosed The job closed before its result was collected.
     * @throws \LibTmux\Exception\ProgramStatusUnavailable tmux could not attribute a status to this execution.
     * @throws \LibTmux\Exception\StaleReference A replacement occupies this pane. Take a fresh snapshot to inspect it.
     * @throws \LibTmux\Exception\TargetGone The job's pane was removed, and its status with it. Close the job.
     * @phpstan-impure
     */
    public function wait(Deadline $deadline, ?callable $cancelled = null): ProgramResult
    {
        return $this->execution->wait($deadline, $cancelled);
    }

    /**
     * Remove this job's private session when its terminal and topology still match, and end its program.
     * tmux hangs up the terminal of a program that is still running. A program that still runs half a second later gets
     * `SIGTERM`, and `SIGKILL` one second after that. Processes the program started are left alone.
     *
     * A job whose pane is already gone closes without an error, and so does a second close.
     *
     * @throws \LibTmux\Exception\TimedOut An outstanding operation still holds the terminal, or tmux did not answer in time. Nothing is released. Close again.
     * @throws \LibTmux\Exception\StaleReference The pane, window links or session topology changed. Inspect the surviving session. Every later close throws it again.
     */
    public function close(): void
    {
        $this->execution->remove();
    }
}
