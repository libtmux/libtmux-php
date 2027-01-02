# Changelog

## Unreleased

The guides, examples and API reference are on
[libtmux.org/php](https://libtmux.org/php/).

The capability manifest lists program runs under the IDs the ports share.
`program-argv` covers a `Program::argv()` given to `Server::newSession()` or
`PaneTarget::splitHorizontal()`, from tmux 3.3a. `program-owned` covers a
retained program's exit code or signal, its bounded final screen and its
removal, from tmux 3.7.
[Capability manifest](capabilities.json)

`Server::startProgram()` previously ran on tmux 3.3a and later. It now needs
tmux 3.7, and throws `UnsupportedFeature` on an older daemon before it creates
anything. tmux 3.7 is the first release that looks for unread output on every
pane before it marks the pane dead.
[Start a program](docs/api.md#libtmux-server-startprogram) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384)

On tmux 3.7 through 3.8b, the final screen can lack the end of the output of a
program that exits right after writing it. The exit code and signal are exact.
[Wait for a job](docs/api.md#libtmux-programjob-wait)

`ProgramJob::wait()` previously ran to its deadline when a program left
unread output at its exit and tmux held its pane open. It now returns the
status tmux recorded, and the screen once it stops changing. A process that
the program left behind can keep writing there. If the screen still changes
after one second, the wait returns the screen of that moment. Shortly before its
deadline the wait returns the status with the screen as last read, and
`$clipped` is true if that screen was not final. Sending input to such a pane
throws `PaneDied`.
[Wait for a job](docs/api.md#libtmux-programjob-wait)

On tmux 3.7 through 3.7c, `ProgramResult::$clipped` was previously false for a
program that ended on the alternate screen, although the rows it had printed
before were missing. It is now true, as it is on tmux 3.8.
[Program result](docs/api.md#libtmux-programresult)

`ProgramResult::$clipped` was previously false when another client had made
the program's window lower, although tmux then deletes rows below the cursor.
It is now true once a wait has seen the window get lower, also when no row was
lost. `completeLines()` can then return a wrapped line without its end.
[Program result](docs/api.md#libtmux-programresult) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/screen.c#L409-L432)

`ProgramResult::completeLines()` previously returned the last row of the screen
also when tmux marks it as wrapped, as it does once a text was too long for that
row. It now leaves the row out, and `$lastLineComplete` is false.
[Complete lines](docs/api.md#libtmux-programresult-completelines)

When another client copied the pane to a command with `pipe-pane`, closing a
job after its wait previously cut off the output that the command had not read.
`ProgramJob::wait()` now waits until the command has read everything, or until
shortly before the deadline. `ProgramJob::close()` alone does not wait.
[Wait for a job](docs/api.md#libtmux-programjob-wait) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384)

`ProgramJob::wait()` previously paused 10 ms between two reads of the
program's status. The pause now starts at 10 ms and grows by half after each
read, up to 100 ms. A wait can return up to 100 ms later for a long program.
[Wait for a job](docs/api.md#libtmux-programjob-wait)

Starting, reading, waiting for and closing a job previously threw
`StaleReference` or `TargetGone` at times on a busy machine, although the
job had not changed. From tmux 3.7 a format expands to nothing once that has
taken 100 ms, and the library's check then reads as false. A refused command
does not run, so the library now sends it once more. A failed start carried
the same error in `ProgramStartFailed`. `ProgramJob::wait()` threw
`ProgramStatusUnavailable` for the same reason, and now reads the pane again.
[Start a program](docs/api.md#libtmux-server-startprogram) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/format.c#L4194-L4206)

`ProgramStartFailed::recover()` previously failed on every call once the
launcher had waited 30 seconds and ended, and at times when it ran before the
launcher was ready. It now removes the staged session in both cases. It also
took a session list that tmux had cut short for a missing session, returned
null and left the session behind. It now reads such a list again. Once the
daemon had stopped, every call failed. It now returns null if the program was
never released, and otherwise the job, whose `close()` ends the program.
[Recover a start](docs/api.md#libtmux-exception-programstartfailed-recover)

A program from `Server::startProgram()` previously got the launcher's own
values when your environment had a variable named `state`, `attempts` or
`marked`. Where `/bin/sh` is bash, the launcher also ran the file named in
`BASH_ENV`, and its output was part of the result. Neither happens now.
[Start a program](docs/api.md#libtmux-server-startprogram)

One server handle has room for six open jobs. `Server::startProgram()`
previously threw `ProgramStartFailed` for the next one and left its session
behind until `recover()` was called. It now throws `TransportFailure` before it
creates anything. A job keeps its place until it is closed.

While other commands of the same handle were running, `Server::startProgram()`
and `Server::watchOutput()` could fail for lack of a place although there was
room. They now wait for those commands, within the deadline.
[Start a program](docs/api.md#libtmux-server-startprogram)

`Server::startProgram()` previously threw `ProgramStartFailed` for a program
of about 1,500 to 3,100 bytes, and left a staged session for `recover()` to
remove. It now throws `LengthException` and leaves nothing, as it did for a
longer program. `Program::argv()` states how many bytes each starting call
takes.
[Pass a program](docs/api.md#libtmux-transport-program-argv)

The result of `ProgramJob::wait()` previously held a row the program did not
write. tmux scrolled the dead pane by one row and drew `Pane is dead` with
the status and the time on its last row. A job now clears
`remain-on-exit-format` on its pane, and the row is gone.
[Wait for a job](docs/api.md#libtmux-programjob-wait) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/server-fn.c#L356-L369)

`ProgramJob::close()` and `Server::close()` previously left a program that
ignores `SIGHUP` running after tmux hung up its terminal. They now send it
`SIGTERM` half a second after the hang-up, and `SIGKILL` one second later.
`Server::close()` does this for one program after another. A program that
needs longer to shut down must finish before its job is closed. Processes the
program started are left alone.
[Close a job](docs/api.md#libtmux-programjob-close)

`ProgramJob::close()` previously kept its first failure as its lasting
result. It threw `TargetGone` on every call once the job's pane had been
removed, and `CommandFailed` once the daemon had stopped, and a timed-out
`kill-session` could not be sent again. It now returns when the pane is
already gone or the daemon no longer runs, and still ends the program. When
tmux does not remove the session, only `StaleReference` is kept. After any
other failure the close can be repeated. `Server::close()` ends the program
in both cases. `ProgramJob::wait()` lists `TargetGone` for a removed pane.
[Close a job](docs/api.md#libtmux-programjob-close)

`ProgramJob::close()` previously ended the tmux command that another fiber was
running for the same job. On tmux 3.7 through 3.7c, that could end the daemon
with every session on it, if the command was waiting for a hook of another
client and the hook then printed something. On those releases a close now lets
the command finish, and throws `TimedOut` if that takes more than two seconds.
Only your own deadline or cancellation still ends a command there.
[Close a job](docs/api.md#libtmux-programjob-close)

`ProgramJob::wait()` now checks the pane guard again after capturing output,
so a replacement made during a blocking `after-display-message` or
`after-capture-pane` hook cannot mix another program's rows with this
program's status on tmux 3.7 through 3.7c.

From tmux 3.8, another client can empty a job's pane with `respawn-pane -E` and
put its own text there. `ProgramJob::wait()` previously returned that text as
the program's screen, or ran to its deadline, and `ProgramJob::close()` removed
the pane. Both now throw `StaleReference`, as input to the pane does, and leave
the pane in place. On tmux 3.8 itself, an `after-display-message` hook that runs
`display-message -I` against a non-empty pane can mask an emptied pane; tmux
3.8b clears `pane_tty` and refuses it first.
[Wait for a job](docs/api.md#libtmux-programjob-wait) ·
[tmux 3.8](https://github.com/tmux/tmux/blob/3.8/spawn.c#L458-L464)

## libtmux-php 0.0.1-alpha.1 (2026-12-05)

The PHP library is available under the [MIT License](LICENSE).

Call `Server::linkObservedWindow()` with a `WindowRef`, a `SessionRef`,
and a window index. It refuses stale references and occupied indices.
[Link an observed window](docs/api.md#libtmux-server-linkobservedwindow)

A live pane query retries when its native verification loses the last
session. A stable empty snapshot returns an empty selection.
[Fetch panes](docs/api.md#libtmux-query-panequery-fetch)

The Composer package requires 64-bit Linux, PHP 8.4 or later in the 8.x
line, and tmux 3.3a or later. Symfony Process is now a contributor dependency.
[Install from Composer](README.md)

The default `SyncCommandRunner` starts commands with PHP's `proc_open()`.
Existing calls to `new SymfonyCommandRunner()` use the same implementation.
[Run a command](docs/api.md#libtmux-transport-synccommandrunner-run) ·
[Legacy call](docs/api.md#libtmux-transport-symfonycommandrunner-run)

Both built-in runners collect the reply when a child stops reading stdin early.
After direct-child exit, they allow up to 250 ms to drain
stdout and stderr, within the caller's deadline. Time spent in an output
callback pauses the drain allowance. If a descendant still holds a pipe open,
`TransportFailure` carries the observed exit code and signal.

Both runners and private tmux daemons inherit variables set only with `putenv()`.
On the CLI, values in `$_ENV` take precedence over process variables. Caller
overrides take precedence over both. Pass web request fields explicitly.

A direct call that relied on a shell's exit 126 or 127 for a command that could
not start can now receive `TransportFailure` with `DispatchState::NotStarted`.
Bare executable names use the child's `PATH`. An unset `PATH` uses
`/bin:/usr/bin` and an empty `PATH` searches the working directory. When PHP
needs the resolved path to launch the command, the child can see that path as
OS `argv[0]`. `CommandResult::$argv` retains the caller's original vector.

`Server::watchOutput()` previously declared `never` and always threw
`UnsupportedFeature`. Pass a session from a snapshot to receive an
`OutputSubscription`. A call without a session still throws.

Install `revolt/event-loop:^1` in the application and pass a `RevoltRunner` to
the server. Use matching tmux 3.7, 3.7a or 3.8 clients and daemons. tmux can
silently omit pane output. Redraw from a fresh snapshot and pane capture after
`OutputLost` and periodically while the stream is quiet.
[Live example](examples/watch-output.php)

`Server::startProgram()` on a private server retains the terminal, exit code or
signal of a short-lived program. Call `wait()` to read the result, then close
the job. Sending input after exit raises `PaneDied`.
[Retained program](examples/retained-program.php)

A result keeps up to 200 physical history rows and 1 MiB of terminal data. When
tmux clears or evicts a wrapped prefix, `clipped` reports uncertainty and
`completeLines()` excludes the unverified first row. On tmux without history
counters, the launcher can reserve one blank row in pristine native scrollback.
The row stays outside the result and its limits.
[Terminal result](docs/api.md#libtmux-programresult)

An observed pane is bound to its original socket and daemon. If the socket
reaches a replacement, take a fresh snapshot and select the pane again. An
endpoint that cannot be verified still permits inspection.
[Recover a reference](examples/recover-reference.php)
