<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Support\TmuxVersion;
use RuntimeException;
use Throwable;

/** @internal */
final class OwnedDaemon
{
    public const string GENERATION_OPTION = '@libtmux_generation';

    /** @var array{int, int}|null */
    private ?array $socketIdentity = null;
    private bool $verified = false;
    private bool $hasConfig = false;
    private bool $collectDiagnostics = true;
    private bool $closed = false;
    private ?ChildProcess $process = null;
    private string $startupStdout = '';
    private string $startupStderr = '';
    public readonly Endpoint $endpoint;
    public private(set) ?SocketLease $lease = null;

    private function __construct(
        string $executable,
        private readonly string $directory,
        public readonly string $generation,
        private readonly CommandRunner $runner,
        private readonly ProcessScope $processes,
    ) {
        $socket = $directory . '/s';
        $this->endpoint = Endpoint::privateSocket($executable, $socket);
    }

    /** @param (callable(): bool)|null $cancelled */
    public static function start(string $executable, Deadline $deadline, ?callable $cancelled, CommandRunner $runner, ProcessScope $processes): self
    {
        Endpoint::validateArgument($executable, 'tmux executable');
        $executable = Endpoint::executablePath($executable);
        if ($runner instanceof LocalCommandRunner) {
            $runner->requireExecutable($executable);
        }
        try {
            $versionResult = $runner->run([$executable, '-V'], $deadline, Endpoint::PRIVATE_ENVIRONMENT, cancelled: $cancelled, output: new OutputPolicy(4096, 4096));
        } catch (Cancelled) {
            throw new CancelledBeforeDispatch('Private creation was cancelled during the executable check.');
        } catch (TimedOut) {
            throw new TimedOut('The deadline expired before private creation.');
        } catch (OutputLimitExceeded) {
            throw new OutputLimitExceeded('The executable version reply exceeded its output limit.');
        } catch (TransportFailure $failure) {
            throw new TransportFailure('The executable check failed before private creation.', exitCode: $failure->exitCode, terminationSignal: $failure->terminationSignal);
        }
        if ($versionResult->dispatch !== DispatchState::Replied || $versionResult->terminationSignal !== null) {
            throw new TransportFailure('The executable check ended without a complete reply.', exitCode: $versionResult->exitCode, terminationSignal: $versionResult->terminationSignal);
        }
        if ($versionResult->exitCode !== 0) {
            throw new CommandFailed("The tmux executable check failed with status $versionResult->exitCode.", $versionResult->exitCode, $versionResult->stdout, $versionResult->stderr, dispatch: DispatchState::NotStarted);
        }
        if (preg_match('/\A[^\x00-\x1f]+ ([^\s]+)\n\z/', $versionResult->stdout, $version) !== 1) {
            throw new TransportFailure('The tmux executable returned a malformed version reply.');
        }
        TmuxVersion::requireCore($version[1]);
        $directory = rtrim(sys_get_temp_dir(), '/') . '/libtmux-php-' . bin2hex(random_bytes(8));
        $generation = bin2hex(random_bytes(16));
        if (!mkdir($directory, 0o700)) {
            throw new RuntimeException("Cannot create private tmux directory '$directory'.");
        }

        $owner = null;
        try {
            $owner = new self($executable, $directory, $generation, $runner, $processes);
            $config = $directory . '/tmux.conf';
            $owner->hasConfig = true;
            if (!chmod($directory, 0o700)
                || file_put_contents($config, 'set-option -s ' . self::GENERATION_OPTION . ' ' . $owner->generation . "\n") === false
                || !chmod($config, 0o600)) {
                throw new RuntimeException("Cannot configure the private tmux directory '$directory'.");
            }
            $owner->process = $processes->open(
                [$executable, '-u', '-D', '-f', $config, '-S', $directory . '/s'],
                $deadline,
                $owner->endpoint->environment,
                $cancelled,
                static fn(string $bytes) => $owner->retainDiagnostic($owner->startupStdout, $bytes),
                static fn(string $bytes) => $owner->retainDiagnostic($owner->startupStderr, $bytes),
            );
            $owner->awaitStartup($deadline, $cancelled);
            $owner->discardDiagnostics();
            self::removeFile($config);
            $owner->hasConfig = false;

            return $owner;
        } catch (Throwable $failure) {
            try {
                if ($owner !== null) {
                    if (!$owner->verified && $owner->process?->isRunning()) {
                        // Cancellation may arrive just as tmux binds. Identify that socket before stopping the child.
                        try {
                            $owner->awaitStartup(Deadline::afterSeconds(0.25), null, true);
                        } catch (Throwable) {
                            // A socket with unproven ownership stays in place.
                        }
                    }
                    $owner->close();
                } elseif (!rmdir($directory)) {
                    throw new RuntimeException("Cannot remove private tmux directory '$directory'.");
                }
            } catch (Throwable $cleanup) {
                throw new RuntimeException($failure->getMessage() . ' Cleanup failed: ' . $cleanup->getMessage(), previous: $failure);
            }

            throw $failure;
        }
    }

    private function retainDiagnostic(string &$buffer, string $bytes): void
    {
        if ($this->collectDiagnostics) {
            $this->processes->reserveBytes(min(strlen($bytes), 4096 - strlen($buffer)), DispatchState::Started);
            $buffer = substr($buffer . substr($bytes, -4096), -4096);
        }
    }

    private function discardDiagnostics(): void
    {
        $this->collectDiagnostics = false;
        $this->processes->releaseBytes(strlen($this->startupStdout) + strlen($this->startupStderr));
        $this->startupStdout = $this->startupStderr = '';
    }

    /** @param (callable(): bool)|null $cancelled */
    private function awaitStartup(Deadline $deadline, ?callable $cancelled, bool $cleanup = false): void
    {
        $socket = $this->directory . '/s';
        $anchor = $this->directory . '/owned-socket';
        $prefix = 'libtmux-private-' . $this->generation . '-';
        $runner = $cleanup && !$this->runner instanceof ScopedCommandRunner ? new SymfonyCommandRunner() : $this->runner;
        $process = $this->process ?? throw new RuntimeException('The private tmux child has not started.');
        $match = '#{==:#{' . self::GENERATION_OPTION . '},' . $this->generation . '}';
        $format = $prefix . '#{version}/#{pid}/#{start_time}/' . $match;
        while (true) {
            $this->processes->check($deadline, $cancelled, DispatchState::Started);
            $running = $process->isRunning();
            if (($failure = $process->failure()) !== null) {
                throw $failure;
            }
            if (!$running) {
                $process->wait($deadline, $cancelled);
                $status = $process->exitCode() ?? -1;
                throw new CommandFailed("Private tmux exited during startup with status $status.", $status, $this->startupStdout, $this->startupStderr);
            }
            clearstatcache(true, $socket);
            if ($this->socketIdentity === null && file_exists($socket)) {
                // Probe the retained inode so the path cannot be swapped between identification and close.
                if (!link($socket, $anchor)) {
                    throw new RuntimeException('Cannot retain the private tmux socket inode.');
                }
                $identity = lstat($anchor);
                if ($identity === false) {
                    throw new RuntimeException('Cannot identify the private tmux socket inode.');
                }
                $this->socketIdentity = [$identity['dev'], $identity['ino']];
            }
            if ($this->socketIdentity !== null) {
                // run-shell -C reports formatted text in a parse error without invoking tmux after-hooks.
                $executable = $cleanup ? $this->nativeServerExecutable($socket) : $this->endpoint->executable;
                $argv = [$executable, '-u', '-N', '-S', $anchor, 'run-shell', '-C', $format];
                $result = $runner->run($argv, $deadline, $this->endpoint->environment, cancelled: $cancelled, output: new OutputPolicy(4096, 4096));
                if ($result->dispatch !== DispatchState::Replied) {
                    throw new RuntimeException('The private tmux readiness probe returned without a complete reply.');
                }
                $error = $result->stderr;
                $pattern = '~\Aunknown command: ' . $prefix . '([^/\r\n]+)/([1-9][0-9]*)/[0-9]+/1\n\z~';
                if ($result->exitCode === 1 && $result->terminationSignal === null && $result->stdout === '' && preg_match($pattern, $error, $observed) === 1
                    && $observed[2] === (string) $process->pid) {
                    $this->verified = true;
                    TmuxVersion::requireCore($observed[1]);
                    clearstatcache(true, $socket);
                    $published = @lstat($socket);
                    if ($published === false || [$published['dev'], $published['ino']] !== $this->socketIdentity) {
                        throw new RuntimeException('The published private tmux socket changed during startup.');
                    }

                    $this->lease = SocketLease::owned($socket, $anchor, ...$this->socketIdentity);

                    return;
                }
                if (!str_contains($error, 'no server running') && !str_contains($error, 'error connecting')) {
                    throw new RuntimeException('Cannot identify the private tmux daemon.');
                }
            }
            $this->processes->delay(min(0.001, $deadline->remainingSeconds()));
        }
    }

    private function nativeServerExecutable(string $socket): string
    {
        // A configured launcher may delay its ordinary clients. Reuse the exact Linux foreground image
        // only after identifying a native tmux server running our complete private startup arguments.
        $proc = '/proc/' . $this->process?->pid;
        $exe = $proc . '/exe';
        $path = @readlink($exe);
        $cmdline = @file_get_contents($proc . '/cmdline');
        if ($path !== false && basename($path) === 'tmux' && @file_get_contents($proc . '/comm') === "tmux: server\n"
            && @file_get_contents($exe, length: 4) === "\x7fELF" && $cmdline !== false) {
            $argv = explode("\0", rtrim($cmdline, "\0"));
            if (array_slice($argv, 1) === ['-u', '-D', '-f', $this->directory . '/tmux.conf', '-S', $socket]) {
                return $exe;
            }
        }

        return $this->endpoint->executable;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->discardDiagnostics();
        $this->process?->close();
        $this->lease?->close();
        $socket = $this->directory . '/s';
        $anchor = $this->directory . '/owned-socket';
        clearstatcache();
        $current = @lstat($socket);
        $original = @lstat($anchor);
        $hasAnchor = $original !== false && [$original['dev'], $original['ino']] === $this->socketIdentity;
        if ($this->verified && $hasAnchor && $current !== false && [$current['dev'], $current['ino']] === $this->socketIdentity) {
            self::removeFile($socket);
        }
        if ($hasAnchor) {
            self::removeFile($anchor);
        }
        if ($this->hasConfig) {
            self::removeFile($this->directory . '/tmux.conf');
        }
        if (!@rmdir($this->directory) && is_dir($this->directory)) {
            $entries = scandir($this->directory);
            if ($entries === false || $entries === ['.', '..']) {
                throw new RuntimeException("Cannot remove private tmux directory '$this->directory'.");
            }
            // A replacement daemon or another file still occupies the directory.
        }
        $this->closed = true;
    }

    private static function removeFile(string $path): void
    {
        if (!@unlink($path) && @lstat($path) !== false) {
            throw new RuntimeException("Cannot remove private tmux file '$path'.");
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Explicit close() reports cleanup failures to the caller.
        }
    }
}
