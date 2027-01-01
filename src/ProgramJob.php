<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Transport\Deadline;
use LibTmux\Transport\ProgramExecution;

/**
 * A running or completed program on the terminal allocated for this execution.
 * Sending input after the program exits throws {@link \LibTmux\Exception\PaneDied}. Read its result with {@link self::wait()}.
 *
 * From tmux 3.8 another client can empty the pane with `respawn-pane -E` and put its own text there. Input,
 * {@link self::wait()} and {@link self::close()} then throw {@link \LibTmux\Exception\StaleReference}. On tmux 3.8 itself,
 * reading the pane returns that text.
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
     * On every tmux release that runs a program here, 3.7 through 3.8b, the screen can lack the end of the output of a program that exits
     * right after writing it. The exit code and signal are exact. tmux
     * {@link https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384 looks for unread output} before it marks the pane of a program
     * it has collected dead, and the end can still be missing. While another client in control mode does not read its output, tmux
     * stops reading the pane, and what the program writes from then on can be missing too. `clipped` reports neither.
     *
     * tmux can also hold the pane open after the program has gone, when output was unread at the exit. By then it has
     * {@link https://github.com/tmux/tmux/blob/3.8/server.c#L498-L503 recorded the program's status}. The wait returns that status,
     * and the screen once it stops changing. A process that the program left behind can keep writing there. If the screen still
     * changes after one second, the wait returns the status with the screen of that moment.
     *
     * Another client can let `pipe-pane` copy the output to a command, such as a log. tmux keeps the pane open until that
     * command has taken all of it. The wait lasts as long, and ends one second before the deadline at the latest. It then
     * returns the status although the command is not done.
     *
     * @param Deadline $deadline When to stop waiting. The program keeps running.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws \LibTmux\Exception\Cancelled This wait was cancelled. Another waiter can still collect the result.
     * @throws \LibTmux\Exception\TimedOut Wait again with a new deadline.
     * @throws \LibTmux\Exception\ProgramClosed The job closed before its result was collected.
     * @throws \LibTmux\Exception\ProgramStatusUnavailable tmux could not attribute a status to this execution.
     * @throws \LibTmux\Exception\StaleReference Another client gave this pane another program, or emptied it. Take a fresh snapshot to inspect it.
     * @throws \LibTmux\Exception\TargetGone The job's pane was removed, and its status with it. Close the job.
     * @throws \LibTmux\Exception\TransportFailure tmux did not answer, or its daemon has stopped and the status went with it. Close the job.
     * @phpstan-impure
     */
    public function wait(Deadline $deadline, ?callable $cancelled = null): ProgramResult
    {
        return $this->execution->wait($deadline, $cancelled);
    }

    /**
     * Remove this job's private session when its terminal and topology still match, and end its program.
     * tmux hangs up the terminal of a program that is still running. A program that still runs half a second later gets
     * `SIGTERM`, and `SIGKILL` one second after that. Processes the program started are left alone. So is a program that
     * ignores the hang-up and has moved to another controlling terminal, because the job can then no longer tell that it is
     * the program.
     *
     * Output that another client's `pipe-pane` command has not taken yet is lost with the pane. {@link self::wait()} waits
     * for that command, and a close does not.
     *
     * A job whose pane is already gone, or whose daemon no longer listens on its socket, closes without an error and
     * still ends the program. So does a second close.
     *
     * @throws \LibTmux\Exception\TimedOut An outstanding operation still holds the terminal, or tmux did not answer in time. Nothing is released. Close again.
     * @throws \LibTmux\Exception\StaleReference Another client changed the job's pane, window or session, or the socket changed. Nothing is removed, a running program keeps running, and every later close throws it again. To end the program, close the server, which also stops its daemon and every other session on it.
     * @throws \LibTmux\Exception\TransportFailure tmux did not remove the session, or the program outlived `SIGKILL`. Nothing is released. Close again, or close the server.
     * @throws \RuntimeException The session and the program are gone, and a private launch file could not be removed. Every later close throws it again.
     */
    public function close(): void
    {
        $this->execution->remove();
    }
}
