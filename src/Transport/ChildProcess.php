<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use InvalidArgumentException;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnreapedChild;
use Stringable;
use Throwable;

/** @internal A direct child. Its first terminal wait status and each pipe's EOF are independent. */
final class ChildProcess
{
    private const int BYTES_PER_TURN = 65_536;
    private const string DEFAULT_SEARCH_PATH = '/bin:/usr/bin';

    public readonly int $pid;
    /** @var resource|null */
    private $process;
    /** @var array<int, resource> */
    private array $pipes;
    /** @var array<int, string> */
    private array $watchers = [];
    private ?string $monitor = null;
    /** @var (Closure(): void)|null */
    private ?Closure $wake = null;
    private int $offset = 0;
    private ?int $exitedAt = null;
    private int $activeConsumers = 0;
    private int $consumersSince = 0;
    private int $drainAllowance = 250_000_000;
    private ?int $exitCode = null;
    private ?int $terminationSignal = null;
    private ?Throwable $failure = null;
    private bool $closing = false;
    private ?UnreapedChild $cleanupFailure = null;

    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string> $environment
     * @param (Closure(string): void)|null $onStdout
     * @param (Closure(string): void)|null $onStderr
     * @param (Closure(): void)|null $onEnd
     */
    public function __construct(
        private readonly ProcessScope $scope,
        array $argv,
        array $environment,
        ?string $cwd,
        private ?string $input,
        private ?Closure $onStdout,
        private ?Closure $onStderr,
        private ?Closure $onEnd,
    ) {
        $path = $environment['PATH'] ?? null;
        if (!str_contains($argv[0], '/') && ($path === null || $path !== getenv('PATH', local_only: true))) {
            // PHP builds using posix_spawnp may search the parent's PATH instead of the child's.
            $argv[0] = self::findExecutable($argv[0], $path, $cwd)
                ?? throw new TransportFailure('The child executable was not found on its PATH.');
        }
        // PHP omits empty associative values. A list of name=value strings preserves them.
        $pairs = [];
        foreach ($environment as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        // @phpstan-ignore argument.type (The core stub omits the numeric keys in PHP’s name=value form.)
        $process = @proc_open($argv, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $cwd, $pairs);
        if (!is_resource($process)) {
            throw new TransportFailure('The child process could not be started.');
        }
        $this->process = $process;
        $this->pipes = $pipes;
        $status = proc_get_status($process);
        $this->pid = $status['pid'];
        $this->observe($status);
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        if ($input === '') {
            $this->closeInput();
        }
        $driver = $scope->driver;
        if ($driver !== null) {
            foreach ($this->pipes as $fd => $pipe) {
                if ($fd === 0 && $input === null) {
                    continue;
                }
                $ready = fn() => $this->service($fd);
                $id = $fd === 0 ? $driver->onWritable($pipe, $ready) : $driver->onReadable($pipe, $ready);
                $this->watchers[$fd] = $driver->unreference($id);
            }
            // PHP exposes waitpid through proc_get_status(), also when all three pipes closed first.
            $this->monitor = $driver->unreference($driver->repeat(0.01, $this->poll(...)));
        }
    }

    public static function findExecutable(string $executable, ?string $path, ?string $cwd): ?string
    {
        clearstatcache();
        $hasDirectory = str_contains($executable, '/');
        $directories = $hasDirectory ? [''] : explode(PATH_SEPARATOR, $path ?? self::DEFAULT_SEARCH_PATH);
        foreach ($directories as $directory) {
            $file = $hasDirectory ? $executable : ($directory === '' ? '.' : $directory) . '/' . $executable;
            if ($cwd !== null && !str_starts_with($file, '/')) {
                $file = $cwd . '/' . $file;
            }
            if (is_file($file) && is_executable($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $overrides
     * @return array<string, string>
     */
    public static function environment(array $argv, array $overrides): array
    {
        foreach ($argv as $argument) {
            if (str_contains($argument, "\0")) {
                throw new InvalidArgumentException('An OS argument cannot contain a NUL byte.');
            }
        }
        $environment = getenv();
        $cli = in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true);
        if (!$cli) {
            $environment = self::webEnvironment($environment);
        }
        foreach ($overrides as $name => $value) {
            if ($name === '' || strpbrk($name, "=\0") !== false || ($value !== false && str_contains($value, "\0"))) {
                throw new InvalidArgumentException('Invalid child environment entry.');
            }
            if ($value === false) {
                unset($environment[$name]);
            } else {
                $environment[$name] = $value;
            }
        }
        if ($cli) {
            $environment = self::applicationEnvironment($overrides) + $environment;
        }
        if (isset($environment['SYMFONY_DOTENV_VARS']) && !isset($overrides['SYMFONY_DOTENV_VARS'])) {
            // Keep caller overrides authoritative when the child loads Dotenv.
            $names = explode(',', $environment['SYMFONY_DOTENV_VARS']);
            $environment['SYMFONY_DOTENV_VARS'] = implode(',', array_diff($names, array_keys($overrides)));
        }

        return $environment;
    }

    /**
     * @param array<string, string|false> $overrides
     * @return array<string, string>
     */
    private static function applicationEnvironment(array $overrides): array
    {
        $environment = [];
        foreach ($_ENV as $key => $value) {
            $name = (string) $key;
            if (isset($overrides[$name]) || $value === false
                || in_array($name, ['', 'argc', 'argv', 'ARGC', 'ARGV'], true)
                || strpbrk($name, "=\0") !== false
                || ($value !== null && !is_scalar($value) && !$value instanceof Stringable)) {
                continue;
            }
            $value = (string) $value;
            if (!str_contains($value, "\0")) {
                $environment[$name] = $value;
            }
        }
        return $environment;
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, string>
     */
    private static function webEnvironment(array $environment): array
    {
        $inherited = [];
        foreach (array_keys($environment) as $key) {
            $name = (string) $key;
            // CGI can put request metadata in the OS environment itself.
            if (str_starts_with($name, 'HTTP_') || str_starts_with($name, 'ORIG_') || str_starts_with($name, 'REDIRECT_')
                || in_array($name, [
                    'AUTH_TYPE', 'CONTENT_LENGTH', 'CONTENT_TYPE', 'DOCUMENT_ROOT', 'DOCUMENT_URI', 'GATEWAY_INTERFACE',
                    'HTTPS', 'PATH_INFO', 'PATH_TRANSLATED', 'PHP_AUTH_DIGEST', 'PHP_AUTH_PW', 'PHP_AUTH_USER', 'PHP_SELF',
                    'QUERY_STRING', 'REMOTE_ADDR', 'REMOTE_HOST', 'REMOTE_IDENT', 'REMOTE_PORT', 'REMOTE_USER',
                    'REQUEST_METHOD', 'REQUEST_SCHEME', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT', 'REQUEST_URI',
                    'SCRIPT_FILENAME', 'SCRIPT_NAME', 'SCRIPT_URI', 'SCRIPT_URL', 'SERVER_ADDR', 'SERVER_ADMIN',
                    'SERVER_NAME', 'SERVER_PORT', 'SERVER_PROTOCOL', 'SERVER_SIGNATURE', 'SERVER_SOFTWARE',
                ], true)) {
                continue;
            }
            // FastCGI also overlays request values when getenv() is called without a name.
            $value = getenv($name, local_only: true);
            if (is_string($value)) {
                $inherited[$name] = $value;
            }
        }
        return $inherited;
    }

    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     */
    public static function requestBytes(array $argv, array $environment): int
    {
        $size = 0;
        foreach ($argv as $argument) {
            $size += strlen($argument) + 1;
        }
        foreach ($environment as $name => $value) {
            $size += strlen($name) + ($value === false ? 0 : strlen($value)) + 2;
        }

        return $size;
    }

    public function failure(): ?Throwable
    {
        return $this->failure;
    }

    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    public function terminationSignal(): ?int
    {
        return $this->terminationSignal;
    }

    /** @phpstan-impure */
    public function isRunning(): bool
    {
        $this->poll();

        return $this->exitedAt === null;
    }

    /** @param (callable(): bool)|null $cancelled */
    public function wait(Deadline $deadline, ?callable $cancelled): void
    {
        do {
            if ($this->failure === null) {
                try {
                    $this->scope->check($deadline, $cancelled, DispatchState::Started);
                } catch (Throwable $interruption) {
                    // A cancellation callback can suspend while a pipe consumer fails.
                    throw $this->failure ?? $interruption;
                }
                $this->poll();
            }
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($this->process === null) {
                return;
            }
            $driver = $this->scope->driver;
            if ($driver === null) {
                $this->scope->delay(min(0.005, $deadline->remainingSeconds()));
                continue;
            }
            $suspension = $driver->getSuspension();
            $this->wake = static fn() => $suspension->resume();
            $timeout = $deadline->remainingSeconds();
            $timer = $driver->delay($cancelled === null ? $timeout : min(0.01, $timeout), $this->wakeWaiter(...));
            try {
                $suspension->suspend();
            } finally {
                $driver->cancel($timer);
                $this->wake = null;
            }
        } while (true);
    }

    private function wakeWaiter(): void
    {
        $wake = $this->wake;
        $this->wake = null;
        if ($wake !== null) {
            $wake();
        }
    }

    /** @param array{running: bool, signaled: bool, termsig: int, exitcode: int, ...} $status */
    private function observe(array $status): void
    {
        if ($status['running']) {
            return;
        }
        $this->exitedAt = hrtime(true);
        if ($status['signaled'] && $status['termsig'] > 0) {
            $this->terminationSignal = $status['termsig'];
            $this->exitCode = 128 + $status['termsig'];
        } elseif ($status['exitcode'] >= 0) {
            $this->exitCode = $status['exitcode'];
        } else {
            $this->failure ??= new TransportFailure('The direct child exited without an available wait status.', DispatchState::Started);
        }
    }

    private function poll(): void
    {
        if ($this->process === null) {
            return;
        }
        if ($this->exitedAt === null) {
            $this->observe(proc_get_status($this->process));
        }
        if ($this->scope->driver === null) {
            foreach (array_keys($this->pipes) as $fd) {
                $this->service($fd);
            }
        }
        if ($this->exitedAt !== null) {
            $this->closeInput();
            if ($this->activeConsumers === 0 && hrtime(true) - $this->exitedAt > $this->drainAllowance && $this->pipes !== []) {
                $this->failure ??= new TransportFailure(
                    'The direct child exited while a descendant held its output pipe open.',
                    DispatchState::Started,
                    $this->exitCode,
                    $this->terminationSignal,
                );
                $this->closePipe(1);
                $this->closePipe(2);
            }
            if ($this->pipes === []) {
                $this->reap();
            }
        }
    }

    private function service(int $fd): void
    {
        $watcher = $this->watchers[$fd] ?? null;
        if ($watcher !== null) {
            $this->scope->driver?->disable($watcher);
        }
        try {
            if ($fd === 0) {
                $this->write();
            } else {
                $this->read($fd);
            }
        } catch (Throwable $failure) {
            $this->failure ??= $failure;
            $this->closePipe($fd);
            $this->wakeWaiter();
        } finally {
            // A callback may suspend. Its pipe becomes eligible again on the next loop tick.
            if (isset($this->watchers[$fd])) {
                $this->scope->driver?->enable($this->watchers[$fd]);
            } elseif ($watcher !== null) {
                $this->poll();
            }
        }
    }

    private function write(): void
    {
        if ($this->input === null || !isset($this->pipes[0])) {
            return;
        }
        $size = min(self::BYTES_PER_TURN, strlen($this->input) - $this->offset);
        $written = @fwrite($this->pipes[0], substr($this->input, $this->offset, $size));
        if ($written === false) {
            // A command can return a complete reply after declining the rest of its input.
            $this->closeInput();
            return;
        }
        $this->offset += $written;
        if ($this->offset === strlen($this->input)) {
            $this->closeInput();
        }
    }

    private function read(int $fd): void
    {
        $left = self::BYTES_PER_TURN;
        while ($left > 0 && isset($this->pipes[$fd])) {
            $pipe = $this->pipes[$fd];
            $bytes = @fread($pipe, $left);
            if ($bytes === false) {
                throw new TransportFailure('A child output pipe could not be read.', DispatchState::Started);
            }
            if ($bytes === '') {
                if (feof($pipe)) {
                    $this->closePipe($fd);
                }
                return;
            }
            $left -= strlen($bytes);
            $consumer = $fd === 1 ? $this->onStdout : $this->onStderr;
            if ($consumer !== null && $this->failure === null) {
                $this->consume($consumer, $bytes);
            }
        }
    }

    /** @param Closure(string): void $consumer */
    private function consume(Closure $consumer, string $bytes): void
    {
        if (++$this->activeConsumers === 1) {
            $this->consumersSince = hrtime(true);
        }
        try {
            $this->scope->invoke(static fn() => $consumer($bytes));
        } finally {
            if (--$this->activeConsumers === 0 && $this->exitedAt !== null) {
                // A suspended consumer owns its pipe. Only time available to drain counts toward the descendant cutoff.
                $this->drainAllowance += hrtime(true) - max($this->exitedAt, $this->consumersSince);
            }
        }
    }

    public function closeInput(): void
    {
        $this->input = null;
        $this->closePipe(0);
    }

    private function closePipe(int $fd): void
    {
        if (!isset($this->pipes[$fd])) {
            return;
        }
        if (isset($this->watchers[$fd])) {
            $this->scope->driver?->cancel($this->watchers[$fd]);
            unset($this->watchers[$fd]);
        }
        fclose($this->pipes[$fd]);
        unset($this->pipes[$fd]);
        if ($fd === 1 && $this->onEnd !== null) {
            $onEnd = $this->onEnd;
            $this->onEnd = null;
            try {
                $this->scope->invoke($onEnd);
            } catch (Throwable $failure) {
                $this->failure ??= $failure;
            }
        }
    }

    public function close(): void
    {
        $this->scope->assertOutsideCallback();
        if (!$this->closing && $this->process !== null) {
            $this->closing = true;
            $this->closeInput();
            foreach ([15, 9] as $signal) {
                if (!$this->isRunning()) {
                    break;
                }
                if ($this->process !== null) {
                    proc_terminate($this->process, $signal);
                }
                $end = Deadline::afterSeconds(0.25);
                while ($this->isRunning() && $end->remainingSeconds() > 0) {
                    $this->scope->delay(min(0.005, $end->remainingSeconds()));
                }
            }
            $this->closePipe(1);
            $this->closePipe(2);
            $this->poll();
            if ($this->process !== null) {
                // The existing unreferenced monitor keeps the reservation until waitpid succeeds.
                $this->cleanupFailure = new UnreapedChild($this->pid);
            }
        }
        while (!$this->finishedClosing()) {
            $this->scope->delay(0.001);
        }
        if ($this->cleanupFailure !== null) {
            throw $this->cleanupFailure;
        }
    }

    private function finishedClosing(): bool
    {
        return $this->process === null || $this->cleanupFailure !== null;
    }

    private function reap(): void
    {
        if ($this->process === null) {
            return;
        }
        if ($this->monitor !== null) {
            $this->scope->driver?->cancel($this->monitor);
            $this->monitor = null;
        }
        proc_close($this->process);
        $this->process = null;
        $this->onStdout = $this->onStderr = null;
        $this->scope->reaped($this);
        $this->wakeWaiter();
    }
}
