<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Support\Capabilities;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Program;
use LibTmux\Transport\ProgramExecution;

/** @internal */
trait RunsPrograms
{
    /** @var array<string, ProgramExecution> */
    private array $programs = [];

    /**
     * Start a program on its own terminal in this private server and retain the launch attempt's final screen and status.
     * Exit 126 or 127 can also indicate that the launcher could not execute the requested program.
     *
     * The daemon must be tmux 3.7 or later, and the PHP CLI and daemon must share a Linux devpts mount. Processes under the same UID can
     * change the private launch files. A PHP process crash releases its terminal pin and ends its ability to recover the job.
     *
     * `/bin/sh` waits on the terminal until the library has checked it, and then becomes the program. A shell sets its own
     * variables anew, such as `IFS` and `OPTIND`, and dash drops a variable whose name is no shell name, such as `FOO-BAR`.
     * Where `/bin/sh` is bash, the output can begin with its own lines: a warning when it cannot load the locale of `LC_ALL`,
     * and a trace when `SHELLOPTS` holds `xtrace`. If you export `SHELLOPTS`, the program also finds the launcher's own options
     * in it, `errexit`, `nounset` and `posix`.
     *
     * One server handle has room for six open jobs, and for one fewer with each session that {@see Server::watchOutput()} watches.
     * A job keeps its place until it is closed, also after its program has ended, and a failed start until it is recovered.
     * All server handles on one event loop share 31 places, and each private server takes one of them.
     *
     * The private server does not read your tmux configuration. If another client sets a hook on it, that hook can make a start,
     * a wait or a close fail, or add its output to the result. A hook that splits the new window makes every start fail and
     * leaves its session behind. Close the server to remove what such a start left.
     *
     * On tmux 3.7 through 3.7c (tmux 3.5 through 3.7c are affected for ordinary commands too), a hook can also end the daemon
     * with every session on it. That happens when your deadline or your cancellation ends a tmux command of the library while a
     * `run-shell` of that hook still runs, and the `run-shell` then prints something or fails. It goes for every command of a
     * start, a wait or a call on the pane, and for the five seconds that a call without a deadline has. The library ends no
     * command there for a reason of its own.
     *
     * @param Program $program The program and its arguments.
     * @param ?Deadline $deadline When the program must have started. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws UnsupportedFeature Use a private server on tmux 3.7 or later from a Linux PHP CLI process.
     * @throws \LengthException The program is too long for one tmux command, at about 1,400 bytes of executable and arguments. Nothing was started.
     * @throws \LibTmux\Exception\ProgramStartFailed Recover the original operation before attempting another launch.
     * @throws \LibTmux\Exception\TransportFailure The server handle has no room for another job, or the launch was cancelled, ran out of time or could not reach the server. Nothing was started.
     * @see ProgramJob::wait()
     * @example ../examples/retained-program.php
     * @phpstan-impure
     */
    public function startProgram(Program $program, ?Deadline $deadline = null, ?callable $cancelled = null): ProgramJob
    {
        $deadline ??= Deadline::afterSeconds(5);
        $this->processes->check($deadline, $cancelled);
        if ($this->owner === null || PHP_SAPI !== 'cli' || !is_executable(PHP_BINARY) || !function_exists('proc_open') || !is_dir('/dev/pts')) {
            throw new UnsupportedFeature('Retained programs require an owned Linux tmux server and a local PHP CLI.');
        }
        $identity = $this->observeTargetDaemon($deadline, $cancelled);
        Capabilities::requireFeature('program-owned', $identity->release);
        $token = bin2hex(random_bytes(16));
        $execution = new ProgramExecution(
            $token,
            dirname($this->owner->endpoint->socketPath ?? throw new \LogicException('Missing private socket.')),
            $identity,
            $this->runner,
            $this->processes,
            $this->guardedCommand(...),
            $this->pane(...),
            fn(): bool => $this->cleanupFinished && $this->cleanupFailure === null,
            function () use ($token): void {
                unset($this->programs[$token]);
            },
        );
        $this->programs[$token] = $execution;

        return $execution->start($program, $deadline, $cancelled);
    }
}
