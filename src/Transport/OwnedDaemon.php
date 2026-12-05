<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\UnsupportedVersion;
use LibTmux\Support\TmuxVersion;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** @internal */
final class OwnedDaemon
{
    public const string GENERATION_OPTION = '@libtmux_generation';

    /** @var array{int, int}|null */
    private ?array $socketIdentity = null;
    private bool $verified = false;
    private bool $hasConfig = false;
    private bool $closed = false;
    private readonly Process $process;
    public readonly Endpoint $endpoint;

    private function __construct(
        string $executable,
        private readonly string $directory,
        public readonly string $generation,
    ) {
        $socket = $directory . '/s';
        $this->endpoint = Endpoint::select($executable, socketPath: $socket);
        $this->process = new Process(
            [$executable, '-u', '-D', '-f', $directory . '/tmux.conf', '-S', $socket],
            env: ['TMUX' => false, 'TMUX_PANE' => false],
            timeout: null,
        );
        $this->process->disableOutput();
    }

    /** @param (callable(): bool)|null $cancelled */
    public static function start(string $executable, Deadline $deadline, ?callable $cancelled): self
    {
        Endpoint::validateArgument($executable, 'tmux executable');
        [$status, $output, $error] = self::probe([$executable, '-V'], $deadline, $cancelled);
        if ($status !== 0 || preg_match('/\Atmux ([^\r\n]+)\r?\n?\z/', $output, $version) !== 1) {
            throw new UnsupportedVersion("Cannot read the tmux release from '$executable': " . trim($error ?: $output));
        }
        TmuxVersion::requireCore($version[1]);
        $directory = rtrim(sys_get_temp_dir(), '/') . '/libtmux-php-' . bin2hex(random_bytes(8));
        $generation = bin2hex(random_bytes(16));
        if (!mkdir($directory, 0o700)) {
            throw new RuntimeException("Cannot create private tmux directory '$directory'.");
        }

        $owner = null;
        try {
            $owner = new self($executable, $directory, $generation);
            $config = $directory . '/tmux.conf';
            $owner->hasConfig = true;
            if (!chmod($directory, 0o700)
                || file_put_contents($config, 'set-option -s ' . self::GENERATION_OPTION . ' ' . $owner->generation . "\n") === false
                || !chmod($config, 0o600)) {
                throw new RuntimeException("Cannot configure the private tmux directory '$directory'.");
            }
            $deadline->check($cancelled);
            $owner->process->start();
            $owner->awaitStartup($deadline, $cancelled);
            self::removeFile($config);
            $owner->hasConfig = false;

            return $owner;
        } catch (Throwable $failure) {
            try {
                if ($owner !== null) {
                    if (!$owner->verified && $owner->process->isRunning()) {
                        // Cancellation may arrive just as tmux binds. Identify that socket before stopping the child.
                        try {
                            $owner->awaitStartup(Deadline::afterSeconds(0.1), null);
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

    /** @param (callable(): bool)|null $cancelled */
    private function awaitStartup(Deadline $deadline, ?callable $cancelled): void
    {
        $socket = $this->directory . '/s';
        $anchor = $this->directory . '/owned-socket';
        $prefix = 'libtmux-private-' . $this->generation . '-';
        $match = '#{==:#{' . self::GENERATION_OPTION . '},' . $this->generation . '}';
        $format = $prefix . '#{version}/#{pid}/#{start_time}/' . $match;
        while (true) {
            $deadline->check($cancelled);
            if (!$this->process->isRunning()) {
                throw new RuntimeException('Private tmux exited during startup with status ' . $this->process->getExitCode() . '.');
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
                $argv = [$this->endpoint->executable, '-u', '-N', '-S', $anchor, 'run-shell', '-C', $format];
                [$status, $output, $error] = self::probe($argv, $deadline, $cancelled);
                $pattern = '~\Aunknown command: ' . $prefix . '([^/\r\n]+)/([1-9][0-9]*)/[0-9]+/1\n\z~';
                if ($status === 1 && $output === '' && preg_match($pattern, $error, $observed) === 1
                    && $observed[2] === (string) $this->process->getPid()) {
                    $this->verified = true;
                    TmuxVersion::requireCore($observed[1]);

                    return;
                }
                if (!str_contains($error, 'no server running') && !str_contains($error, 'error connecting')) {
                    throw new RuntimeException('Cannot identify the private tmux daemon: ' . trim($error));
                }
            }
            usleep(1_000);
        }
    }

    /**
     * @param non-empty-list<string> $argv
     * @param (callable(): bool)|null $cancelled
     * @return array{int, string, string}
     */
    private static function probe(array $argv, Deadline $deadline, ?callable $cancelled): array
    {
        $deadline->check($cancelled);
        $process = new Process($argv, timeout: null);
        $process->disableOutput();
        $streams = [Process::OUT => '', Process::ERR => ''];
        $overflow = false;
        try {
            $process->start(static function (string $type, string $bytes) use (&$streams, &$overflow): void {
                $remaining = 4096 - strlen($streams[$type]);
                $overflow = $overflow || strlen($bytes) > $remaining;
                $streams[$type] .= substr($bytes, 0, $remaining);
            });
            do {
                $running = $process->isRunning();
                $deadline->check($cancelled);
                if ($overflow) {
                    throw new RuntimeException('The tmux startup probe exceeded its output limit.');
                }
                if ($running) {
                    usleep(1_000);
                }
            } while ($running);

            return [$process->getExitCode() ?? -1, $streams[Process::OUT], $streams[Process::ERR]];
        } finally {
            $process->stop(0.25);
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->process->stop(0.25);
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
