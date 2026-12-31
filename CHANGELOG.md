# Changelog

## Unreleased

The guides, examples and API reference are on
[libtmux.org/php](https://libtmux.org/php/).

The capability manifest lists program runs under the IDs the ports share.
`program-argv` covers a `Program::argv()` given to `Server::newSession()` or
`PaneTarget::splitHorizontal()`, from tmux 3.3a. `program-owned` covers a
retained program's exit code or signal, its bounded final screen and its
removal, from tmux 3.6.
[Capability manifest](capabilities.json)

`Server::startProgram()` previously ran on tmux 3.3a and later. It now needs
tmux 3.6, and throws `UnsupportedFeature` on an older daemon before it creates
anything. tmux 3.6 is the first release that collects every exited child when
it is built with utempter, which a job needs to see its program end.
[Start a program](docs/api.md#libtmux-server-startprogram) ·
[tmux 3.5](https://github.com/tmux/tmux/blob/3.5/server-fn.c#L318-L326) ·
[tmux 3.6](https://github.com/tmux/tmux/blob/3.6/server-fn.c#L320-L329)

On tmux 3.6 through 3.8, the final screen can lack the end of the output of a
program that exits right after writing it. It happens more often before 3.7.
The exit code and signal are exact. tmux closes the terminal when it collects
the program. Before 3.7 it looks for unread bytes first only on a piped pane,
and from 3.7 on every pane.
[Wait for a job](docs/api.md#libtmux-programjob-wait) ·
[tmux 3.6](https://github.com/tmux/tmux/blob/3.6/server-fn.c#L320-L329) ·
[tmux 3.6b](https://github.com/tmux/tmux/blob/3.6b/window.c#L370-L384) ·
[tmux 3.7](https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384)

`ProgramJob::wait()` previously ran to its deadline on tmux 3.7 and later when
a program left unread output at its exit and tmux held its pane open. It now
returns the status tmux recorded, and the screen once it stops changing.
Sending input to such a pane throws `PaneDied`.
[Wait for a job](docs/api.md#libtmux-programjob-wait)

`ProgramJob::wait()` previously asked tmux for the program's status every
10 ms. The pause now starts at 10 ms and grows by half after each poll, up to
100 ms. A wait can return up to 100 ms after a long program ends.
[Wait for a job](docs/api.md#libtmux-programjob-wait)

`Server::startProgram()` previously threw `ProgramStartFailed` for a program
of about 1,500 to 3,100 bytes, and left a staged session for `recover()` to
remove. It now throws `LengthException` and leaves nothing, as it did for a
longer program. `Program::argv()` states how many bytes each starting call
takes.
[Pass a program](docs/api.md#libtmux-transport-program-argv)

The result of `ProgramJob::wait()` previously held a row the program did not
write. tmux scrolled the dead pane by one row and drew `Pane is dead` with
the status and the time on its last row. A job now clears
`remain-on-exit-format` on its pane, so the screen and the history hold only
the program's output.
[Wait for a job](docs/api.md#libtmux-programjob-wait) ·
[tmux 3.6](https://github.com/tmux/tmux/blob/3.6/server-fn.c#L350-L363)

`ProgramJob::close()` and `Server::close()` previously left a program that
ignores `SIGHUP` running after tmux hung up its terminal. They now send it
`SIGTERM` half a second after the hang-up, and `SIGKILL` one second later.
A program that needs longer to shut down must finish before its job is
closed. Processes the program started are left alone.
[Close a job](docs/api.md#libtmux-programjob-close)

`ProgramJob::close()` previously threw `TargetGone` on every call once the
job's pane had been removed, and kept a timed-out `kill-session` as its
lasting result. It now returns when the pane is already gone. A close that
throws `TimedOut` releases nothing and can be repeated. `ProgramJob::wait()`
lists `TargetGone` for a removed pane.
[Close a job](docs/api.md#libtmux-programjob-close)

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
