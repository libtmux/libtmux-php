<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;
use LengthException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedVersion;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneRef;
use LibTmux\Model\SessionRef;
use LibTmux\Model\WindowRef;
use LibTmux\Support\Capabilities;
use LibTmux\Support\TmuxVersion;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\CommandRunner;
use LibTmux\Transport\ControlConnection;
use LibTmux\Transport\DaemonIdentity;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Endpoint;
use LibTmux\Transport\LocalCommandRunner;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\OwnedDaemon;
use LibTmux\Transport\ProcessScope;
use LibTmux\Transport\RawCommand;
use LibTmux\Transport\ScopedCommandRunner;
use LibTmux\Transport\SocketLease;
use LibTmux\Transport\SyncCommandRunner;
use Throwable;

/**
 * A connection to one tmux server. Start a private server with {@link self::createPrivate()}, or use a running one
 * through {@link self::connect()}. Call {@link self::close()} when you finish with either.
 */
final class Server
{
    use ReadsSnapshots;
    use TargetsPanes;
    use PlansQueries;
    use PerformsActions;
    use RunsPrograms;

    /** The absolute path of the socket, or null when the socket was selected by name or left to tmux. */
    public readonly ?string $socketPath;
    /**
     * How the socket was selected: `explicit` for an argument or a private server, `env-socket-path` for
     * `LIBTMUX_SOCKET_PATH`, `env-socket` for `LIBTMUX_SOCKET`, or `tmux-choice` when tmux selects it.
     */
    public readonly string $endpointSource;
    private bool $closed = false;
    private ?SocketLease $lease;
    /** @var array<string, ControlConnection> */
    private array $observers = [];
    private bool $cleanupFinished = false;
    private ?Throwable $cleanupFailure = null;

    private function __construct(
        private readonly Endpoint $endpoint,
        private readonly CommandRunner $runner,
        private readonly ProcessScope $processes,
        private readonly ?OwnedDaemon $owner = null,
    ) {
        $this->lease = $owner?->lease;
        $this->socketPath = $endpoint->socketPath;
        $this->endpointSource = $endpoint->source;
    }

    private function __clone() {}

    /** @return array{CommandRunner, ProcessScope} */
    private static function bindRunner(CommandRunner $runner): array
    {
        if ($runner instanceof ScopedCommandRunner) {
            $handle = $runner->forHandle();

            return [$handle, $handle->processes];
        }

        return [$runner, new ProcessScope()];
    }

    /**
     * Open a borrowed handle. Its first operation contacts tmux. Closing it leaves the daemon running.
     *
     * Pass either a socket path or a socket name. With neither, the library first checks
     * `LIBTMUX_SOCKET_PATH`, then `LIBTMUX_SOCKET` for a name. Otherwise tmux selects its socket.
     * Exact actions require a pinnable socket. A snapshot from an unpinnable path remains readable.
     *
     * @param ?string $socketPath The path of the server's socket.
     * @param ?string $socketName The name of the socket, as `tmux -L` takes it.
     * @param string $executable The tmux program to run, as a name to find on `PATH` or a path.
     * @param CommandRunner $runner How to run tmux. {@link \LibTmux\Transport\RevoltRunner} lets other work continue
     *     meanwhile.
     * @throws InvalidArgumentException Both a socket path and a socket name are given, or a value is blank.
     * @see self::close()
     * @example ../examples/ownership.php
     */
    public static function connect(
        ?string $socketPath = null,
        ?string $socketName = null,
        string $executable = 'tmux',
        CommandRunner $runner = new SyncCommandRunner(),
    ): self {
        [$runner, $processes] = self::bindRunner($runner);

        return new self(Endpoint::select($executable, $socketPath, $socketName), $runner, $processes);
    }

    /**
     * Start an isolated tmux daemon. Close the returned handle in finally to stop the daemon and release its socket.
     *
     * @param string $executable The tmux program to run, as a name to find on `PATH` or a path.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @param CommandRunner $runner How to run tmux. {@link \LibTmux\Transport\RevoltRunner} lets other work continue
     *     meanwhile.
     * @throws UnsupportedVersion Choose a supported tmux executable.
     * @throws TransportFailure Startup failed or was interrupted. Inspect the dispatch state and any diagnostics.
     * @see self::close()
     * @example ../examples/quickstart.php
     * @example ../examples/select-pane.php
     * @phpstan-impure
     */
    public static function createPrivate(
        string $executable = 'tmux',
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
        CommandRunner $runner = new SyncCommandRunner(),
    ): self {
        [$runner, $processes] = self::bindRunner($runner);
        $daemon = OwnedDaemon::start($executable, $deadline ?? Deadline::afterSeconds(5), $cancelled, $runner, $processes);

        return new self($daemon->endpoint, $runner, $processes, $daemon);
    }

    /**
     * Run one tmux command and return its standard output.
     *
     * The library accepts these commands and forms:
     *
     * - `list-sessions` and `list-clients`, alone or with `-F` and a format.
     * - `list-windows` and `list-panes`, alone, with `-F` and a format, or with `-a -F` and a format.
     * - `display-message -p` with a format.
     * - `has-session -t` with a session ID.
     * - `show-options -gqv` with an option name that starts with `@`, and `set-option -g` with such a name and a value.
     * - `show-buffer -b` and `delete-buffer -b` with a buffer name.
     * - `set-buffer -b` with a buffer name and its text, or with a buffer name, `-n` and a new name.
     * - `run-shell` with one shell command.
     * - `break-pane -d -s` with a pane ID.
     *
     * A format is one of `#{version}`, `#{pid}`, `#{start_time}`, `#{session_id}`, `#{session_name}`, `#{window_id}`,
     * `#{window_index}`, `#{pane_id}`, `#{pane_title}` and `#{client_name}`.
     *
     * @phpstan-impure
     * @param list<string> $arguments The command name, then each argument on its own.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws CommandFailed Inspect {@link CommandFailed::diagnostics()} for the client output.
     * @throws InvalidArgumentException The command or its form is not in the list above.
     * @throws TransportFailure Inspect {@link TransportFailure::$dispatch} before retrying a command with side effects.
     */
    public function raw(array $arguments, ?Deadline $deadline = null, ?callable $cancelled = null): string
    {
        $command = RawCommand::validate($arguments);
        $deadline ??= Deadline::afterSeconds(5);
        $identity = $this->observeDaemon($deadline, $cancelled);

        if (str_starts_with($command[0], 'list-') && in_array('-F', $command, true)) {
            return $this->listing($command, $identity, $deadline, $cancelled);
        }

        return $this->guardedCommand($command, $identity, $deadline, $cancelled)->stdout;
    }

    private function requireOpen(): void
    {
        if ($this->closed) {
            throw new EndpointUnavailable('The tmux server handle is closed.');
        }
    }

    private function origin(): string
    {
        $endpoint = $this->endpoint;
        $selector = match (true) {
            $endpoint->socketPath !== null => ['path', $endpoint->socketPath],
            $endpoint->socketName !== null => ['name', $endpoint->socketName, $endpoint->environment['TMUX_TMPDIR']],
            default => ['native', $endpoint->environment['TMUX'], $endpoint->environment['TMUX_TMPDIR']],
        };

        return hash('sha256', serialize($selector));
    }

    /** @param (callable(): bool)|null $cancelled */
    private function observeDaemon(Deadline $deadline, ?callable $cancelled = null, ?SocketLease $lease = null): DaemonIdentity
    {
        $this->requireOpen();
        $lease?->assertFresh();
        if ($this->runner instanceof LocalCommandRunner) {
            $this->runner->requireExecutable($this->endpoint->executable);
        }
        $prefix = 'libtmux-metadata-' . bin2hex(random_bytes(16)) . '-';
        $format = $prefix . '#{version}/#{pid}/#{start_time}';
        $marker = $this->owner?->generation;
        if ($marker !== null) {
            $format .= '/#{==:#{' . OwnedDaemon::GENERATION_OPTION . '},' . $marker . '}';
        }
        try {
            $result = $this->runner->run($this->endpoint->argvAt($lease?->alias, 'run-shell', '-C', $format), $deadline, $this->endpoint->environment, cancelled: $cancelled, output: new OutputPolicy(4096, 4096));
        } catch (Cancelled) {
            throw new CancelledBeforeDispatch('The operation was cancelled during daemon admission.');
        } catch (TimedOut) {
            throw new TimedOut('The deadline expired during daemon admission.');
        } catch (OutputLimitExceeded) {
            throw new OutputLimitExceeded('The daemon admission reply exceeded its output limit.');
        } catch (TransportFailure $failure) {
            throw new TransportFailure('The tmux client failed during daemon admission.', exitCode: $failure->exitCode, terminationSignal: $failure->terminationSignal);
        }
        if ($result->dispatch !== DispatchState::Replied || $result->exitCode !== 1 || $result->terminationSignal !== null || $result->stdout !== ''
            || preg_match('~\Aunknown command: ' . $prefix . '([a-zA-Z0-9.+_-]{1,64})/([1-9][0-9]{0,18})/([1-9][0-9]{0,18})'
                . ($marker !== null ? '/([01])' : '') . '\n\z~', $result->stderr, $observed) !== 1) {
            if ($result->dispatch === DispatchState::Replied && $result->terminationSignal === null && $result->exitCode > 1) {
                throw new CommandFailed("The tmux admission probe failed with status $result->exitCode.", $result->exitCode, $result->stdout, $result->stderr, dispatch: DispatchState::NotStarted);
            }
            if ($result->dispatch === DispatchState::Replied && $result->exitCode === 1 && $result->terminationSignal === null && $result->stdout === ''
                && (str_starts_with($result->stderr, 'error connecting to ') || str_starts_with($result->stderr, 'no server running on ')
                    || str_starts_with($result->stderr, 'connect to '))) {
                throw new EndpointUnavailable('The selected tmux endpoint is unavailable.');
            }
            throw new TransportFailure('The tmux daemon returned a malformed admission reply.', exitCode: $result->exitCode, terminationSignal: $result->terminationSignal);
        }
        TmuxVersion::requireCore($observed[1]);

        return new DaemonIdentity($observed[1], $this->origin(), $observed[2], $observed[3], ($observed[4] ?? '') === '1' ? $marker : null, $lease);
    }

    /** @param (callable(): bool)|null $cancelled */
    private function observeTargetDaemon(Deadline $deadline, ?callable $cancelled, bool $required = true): DaemonIdentity
    {
        $this->requireOpen();
        $observed = null;
        try {
            $path = $this->socketPath;
            if ($path === null) {
                $observed = $this->observeDaemon($deadline, $cancelled);
                $path = $this->endpoint->discoverSocket($this->runner, $observed, $deadline, $cancelled);
            }
            if ($this->lease !== null) {
                try {
                    if ($this->lease->published !== $path) {
                        throw new StaleReference('The tmux selector changed its published socket.');
                    }
                    $this->lease->assertFresh();
                } catch (StaleReference $stale) {
                    if ($this->owner !== null) {
                        throw $stale;
                    }
                    $this->lease->close();
                    $this->lease = null;
                }
            }
            if ($this->lease === null) {
                $observed ??= $this->observeDaemon($deadline, $cancelled);
                $this->requireOpen();
                $this->lease ??= SocketLease::borrow($path);
            }
            $lease = $this->lease;
            $current = $this->observeDaemon($deadline, $cancelled, $lease);
            if (($observed !== null && !$observed->sameDaemon($current)) || ($this->owner !== null && $current->marker === null)) {
                throw new StaleReference('The tmux generation changed while admitting its socket.');
            }
            $lease->assertFresh();

            return $current;
        } catch (UnverifiableTarget|StaleReference $failure) {
            if ($required) {
                throw $failure;
            }

            return $observed ?? $this->observeDaemon($deadline, $cancelled);
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function observeReference(PaneRef|SessionRef $reference, Deadline $deadline, ?callable $cancelled): DaemonIdentity
    {
        $this->requireOrigin($reference->origin);
        $leaseId = $reference->leaseId ?? null;
        $identity = $leaseId === null ? $this->observeDaemon($deadline, $cancelled) : $this->observeTargetDaemon($deadline, $cancelled);
        $this->requireObservedTarget($reference->generation, $identity, $leaseId);

        return $identity;
    }

    /** @param (callable(): bool)|null $cancelled */
    private function observeWindowLink(WindowRef $window, SessionRef $session, Deadline $deadline, ?callable $cancelled): DaemonIdentity
    {
        $this->requireOrigin($window->origin);
        $this->requireOrigin($session->origin);
        $identity = $this->observeTargetDaemon($deadline, $cancelled);
        $this->requireObservedTarget($window->generation, $identity, $window->leaseId);
        $this->requireObservedTarget($session->generation, $identity, $session->leaseId ?? null);

        return $identity;
    }

    private function requireOrigin(string $origin): void
    {
        if ($origin !== $this->origin()) {
            throw new WrongOrigin('The target was observed at another endpoint.');
        }
    }

    private function requireObservedTarget(string $generation, DaemonIdentity $current, ?string $leaseId): void
    {
        if ($generation !== $current->generation) {
            throw new StaleReference('The observed tmux generation has changed.');
        }
        if ($leaseId === null || $current->lease === null) {
            throw new UnverifiableTarget('The target was observed without a verified socket lease.');
        }
        if ($current->lease->id !== $leaseId) {
            throw new StaleReference('The socket lease for this tmux generation has changed.');
        }
    }

    /**
     * @param list<string> $arguments
     * @param (callable(): bool)|null $cancelled
     */
    private function listing(array $arguments, DaemonIdentity $identity, Deadline $deadline, ?callable $cancelled = null): string
    {
        $name = $arguments[0] ?? '';
        $prefix = array_slice($arguments, 1, -1);
        if (!in_array($name, ['list-sessions', 'list-windows', 'list-panes', 'list-clients'], true)
            || !($prefix === ['-F']
                || ($prefix === ['-a', '-F'] && in_array($name, ['list-windows', 'list-panes'], true))
                || ($name === 'list-panes' && count($prefix) === 4 && $prefix[0] === '-a' && $prefix[1] === '-f' && $prefix[3] === '-F'))) {
            throw new InvalidArgumentException('Invalid tmux listing shape.');
        }
        if ($arguments === []) {
            throw new InvalidArgumentException('Missing tmux listing command.');
        }

        return $this->guardedCommand($arguments, $identity, $deadline, $cancelled)->stdout;
    }

    private static function isMissingListingTarget(CommandFailed $failure): bool
    {
        return $failure->dispatch === DispatchState::Replied && $failure->exitCode === 1
            && $failure->terminationSignal === null
            && $failure->diagnostics() === ['stdout' => '', 'stderr' => "no current target\n"];
    }

    /**
     * @param non-empty-list<string> $arguments Validated action or listing arguments.
     * @param list<non-empty-list<string>> $then Validated commands for the same list. tmux stops at the first that fails.
     * @return array{non-empty-list<string>, string, string} Client argv and both refusal tokens.
     */
    private function prepareCommand(array $arguments, DaemonIdentity $identity, ?string $paneId = null, ?string $targetGuard = null, array $then = []): array
    {
        $this->requireOpen();
        $this->requireOrigin($identity->origin);
        $arguments = Capabilities::prepare($arguments, $identity->release);
        $guard = $identity->guard();
        $prefix = 'libtmux-refused-' . bin2hex(random_bytes(16));
        $stale = $prefix . '-stale';
        $gone = $prefix . '-gone';
        $flags = ['if-shell', '-F'];
        $refusal = 'run-shell -C ' . $stale;
        if ($arguments[0] === 'break-pane' && ($arguments[2] ?? null) === '-s') {
            $paneId ??= $arguments[3] ?? null;
        }
        if ($paneId !== null) {
            if (preg_match('/\A%(0|[1-9][0-9]*)\z/', $paneId) !== 1) {
                throw new InvalidArgumentException('An exact pane target requires a numeric pane ID.');
            }
            array_push($flags, '-t', $paneId);
            $refusal = CommandEncoding::branch(['if-shell', '-F', $guard, 'run-shell -C ' . $gone, $refusal]);
            $guard = '#{&&:' . $guard . ',#{==:#{pane_id},' . $paneId . '}}';
        }
        if ($targetGuard !== null) {
            if ($paneId !== null) {
                $refusal = CommandEncoding::branch(['if-shell', '-F', '-t', $paneId, $guard, 'run-shell -C ' . $stale, $refusal]);
            }
            $guard = '#{&&:' . $guard . ',' . $targetGuard . '}';
        }
        $branch = CommandEncoding::branch($arguments);
        foreach ($then as $next) {
            $branch .= ' ; ' . CommandEncoding::branch(Capabilities::prepare($next, $identity->release));
        }
        $identity->lease?->assertFresh();
        $argv = $this->endpoint->argvAt($identity->lease?->alias, ...[...$flags, $guard, $branch, $refusal]);
        if (strlen(implode("\0", $argv)) + 1 > CommandEncoding::MAX_COMMAND_BYTES) {
            throw new LengthException('The tmux command including admission guards exceeds its size limit.');
        }

        return [$argv, $stale, $gone];
    }

    /**
     * @param non-empty-list<string> $arguments Validated action or listing arguments.
     * @param (callable(): bool)|null $cancelled
     * @param list<non-empty-list<string>> $then
     */
    private function guardedCommand(
        array $arguments,
        DaemonIdentity $identity,
        Deadline $deadline,
        ?callable $cancelled = null,
        ?string $paneId = null,
        ?string $targetGuard = null,
        OutputPolicy $output = new OutputPolicy(),
        array $then = [],
    ): CommandResult {
        [$argv, $stale, $gone] = $this->prepareCommand($arguments, $identity, $paneId, $targetGuard, $then);
        $result = $this->runner->run($argv, $deadline, $this->endpoint->environment, cancelled: $cancelled, output: $output);
        if ($result->dispatch !== DispatchState::Replied) {
            throw new TransportFailure('The tmux client returned without a complete reply.', $result->dispatch);
        }
        if ($result->exitCode === 0 && $result->terminationSignal === null) {
            return $result;
        }
        if ($result->exitCode === 1 && $result->terminationSignal === null && $result->stdout === '') {
            if ($result->stderr === "unknown command: $stale\n") {
                throw new StaleReference('The daemon or guarded target changed before the operation could run.');
            }
            if ($result->stderr === "unknown command: $gone\n") {
                throw new TargetGone('The exact target pane is gone.');
            }
        }
        if ($result->terminationSignal !== null || str_starts_with($result->stderr, 'server exited unexpectedly')
            || str_starts_with($result->stderr, 'lost server')) {
            throw new TransportFailure('The tmux client lost its reply.', DispatchState::Started, $result->exitCode, $result->terminationSignal);
        }

        throw new CommandFailed("The tmux command failed with status $result->exitCode.", $result->exitCode, $result->stdout, $result->stderr);
    }

    /**
     * Release this handle. Closing a private handle stops the daemon it owns. A borrowed daemon keeps running.
     * A program from {@see self::startProgram()} that outlives the daemon's hang-up is ended as {@see ProgramJob::close()} ends it,
     * one program after another. Each one that ignores `SIGHUP` and `SIGTERM` adds a second and a half.
     *
     * @example ../examples/ownership.php
     * @phpstan-impure
     */
    public function close(): void
    {
        $this->processes->assertOutsideCallback();
        if (!$this->closed) {
            $this->closed = true;
            try {
                $programs = array_values($this->programs);
                // Stop the owned daemon before removing files its pane launchers may still write.
                foreach ([...array_values($this->observers), $this->processes, ...$programs, $this->lease, $this->owner] as $resource) {
                    try {
                        $resource?->close();
                    } catch (Throwable $failure) {
                        $this->cleanupFailure ??= $failure;
                    }
                }
                // The stopped daemon hung up every pane. End the started programs that ignored it.
                foreach ($programs as $program) {
                    try {
                        $program->terminate();
                    } catch (Throwable $failure) {
                        $this->cleanupFailure ??= $failure;
                    }
                }
            } finally {
                $this->cleanupFinished = true;
            }
        }
        while (!$this->cleanupFinished) {
            $this->processes->delay(0.001);
        }
        if ($this->cleanupFailure !== null) {
            throw $this->cleanupFailure;
        }
    }

    /** Close the handle if it is still open. Only {@link self::close()} reports a failed cleanup. */
    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Explicit close() reports cleanup failures.
        }
    }
}
