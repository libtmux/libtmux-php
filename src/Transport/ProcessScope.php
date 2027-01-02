<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use Fiber;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\TransportFailure;
use LogicException;
use Revolt\EventLoop\Driver;
use Throwable;
use WeakMap;

/** @internal Owns the children, waits and callbacks of one server handle. */
final class ProcessScope
{
    private readonly ProcessBudget $budget;
    /** @var WeakMap<object, true> */
    private readonly WeakMap $callbacks;
    /** @var array<int, ChildProcess> */
    private array $children = [];
    /** @var array<int, bool> Whether a child stays, for each that holds a place of its own. */
    private array $places = [];
    private int $commands = 0;
    private bool $closing = false;
    private bool $closed = false;
    private ?Throwable $closeFailure = null;
    /** @var WeakMap<object, DispatchState>|null */
    private static ?WeakMap $fiberProgress = null;
    /** How far the command has got whose cancellation callback runs outside any fiber. */
    private static ?DispatchState $mainProgress = null;

    public function __construct(public readonly ?Driver $driver = null)
    {
        $this->budget = ProcessBudget::forDriver($driver);
        $this->callbacks = new WeakMap();
    }

    /** @param (callable(): bool)|null $cancelled */
    public function check(Deadline $deadline, ?callable $cancelled, DispatchState $state = DispatchState::NotStarted): void
    {
        $this->assertOutsideCallback();
        $this->requireOpen($state);
        $deadline->check($cancelled === null ? null : fn(): bool => $this->invoke($cancelled), $state);
        if ($cancelled !== null) {
            // A user callback can suspend while another fiber closes this handle.
            $this->requireOpen($state);
        }
    }

    private function requireOpen(DispatchState $state): void
    {
        if ($this->closing) {
            throw new EndpointUnavailable('The tmux server handle is closing.', $state);
        }
    }

    /** How far the command has got whose cancellation callback asks. Null when a runner of the caller's own did not say. */
    public static function progress(): ?DispatchState
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            return self::$mainProgress;
        }

        return self::$fiberProgress[$fiber] ?? null;
    }

    /**
     * Ask a cancellation callback. It reads {@see self::progress()} first, while keeping each fiber's state separate.
     *
     * @param callable(): bool $cancelled
     */
    public static function ask(callable $cancelled, DispatchState $state): bool
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $previous = self::$mainProgress;
            self::$mainProgress = $state;
            try {
                return $cancelled();
            } finally {
                self::$mainProgress = $previous;
            }
        }
        $map = self::$fiberProgress ??= new WeakMap();
        $previous = $map[$fiber] ?? null;
        $map[$fiber] = $state;
        try {
            return $cancelled();
        } finally {
            if ($previous === null) {
                unset($map[$fiber]);
            } else {
                $map[$fiber] = $previous;
            }
        }
    }

    public function assertOutsideCallback(): void
    {
        if (isset($this->callbacks[Fiber::getCurrent() ?? $this])) {
            throw new LogicException('A process callback cannot wait on its own server handle.');
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function invoke(callable $callback): mixed
    {
        $fiber = Fiber::getCurrent() ?? $this;
        $this->callbacks[$fiber] = true;
        try {
            return $callback();
        } finally {
            unset($this->callbacks[$fiber]);
        }
    }

    public function delay(float $seconds): void
    {
        $this->assertOutsideCallback();
        if ($this->driver === null) {
            usleep((int) ceil($seconds * 1_000_000));

            return;
        }
        $suspension = $this->driver->getSuspension();
        $timer = $this->driver->delay($seconds, static fn() => $suspension->resume());
        try {
            $suspension->suspend();
        } finally {
            $this->driver->cancel($timer);
        }
    }

    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     * @param (callable(): bool)|null $cancelled
     */
    public function run(array $argv, Deadline $deadline, array $environment, string $stdin, ?callable $cancelled, OutputPolicy $output): CommandResult
    {
        $start = hrtime(true);
        $stdout = new CommandOutput('stdout', $output->stdoutLimit, $output->tailBytes, $output->onStdout, $this);
        $stderr = new CommandOutput('stderr', $output->stderrLimit, $output->tailBytes, $output->onStderr, $this);
        $size = strlen($stdin);
        $this->beginCommand($size);
        $child = null;
        try {
            $child = $this->spawn($argv, $deadline, $environment, $stdin, $cancelled, $stdout->receive(...), $stderr->receive(...));
            $child->wait($deadline, $cancelled);
            $exit = $child->exitCode();
            if ($exit === null) {
                throw new TransportFailure('The child exited without a status.', DispatchState::Started);
            }

            return new CommandResult($argv, $exit, $stdout->bytes, $stderr->bytes, (hrtime(true) - $start) / 1_000_000_000, $child->terminationSignal());
        } catch (Throwable $failure) {
            try {
                $child?->close();
            } catch (Throwable) {
                // Preserve the operation's first failure. An unreaped child stays with its handle.
            }
            throw $failure;
        } finally {
            $this->endCommand($size + strlen($stdout->bytes) + strlen($stderr->bytes));
        }
    }

    /**
     * Hold stdin open until closeInput() for a daemon, control observer or PTY holder.
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     * @param (callable(): bool)|null $cancelled
     * @param (callable(string): void)|null $onStdout
     * @param (callable(string): void)|null $onStderr
     * @param (callable(): void)|null $onEnd Called once on stdout EOF or closure.
     * @param bool $reserved Whether the caller holds a place from {@see self::reserve()} for this child.
     */
    public function open(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        ?callable $cancelled = null,
        ?callable $onStdout = null,
        ?callable $onStderr = null,
        ?callable $onEnd = null,
        bool $reserved = false,
    ): ChildProcess {
        return $this->spawn($argv, $deadline, $environment, null, $cancelled, $onStdout, $onStderr, $onEnd, $reserved);
    }

    /**
     * Hold a place for one child at a time until {@see self::release()}.
     *
     * @param (callable(): bool)|null $cancelled
     */
    public function reserve(Deadline $deadline, ?callable $cancelled): void
    {
        $this->budget->acquire($this, true, $deadline, $cancelled, 0);
    }

    public function release(): void
    {
        $this->budget->release($this, true);
    }

    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string|false> $environment
     * @param (callable(): bool)|null $cancelled
     * @param (callable(string): void)|null $onStdout
     * @param (callable(string): void)|null $onStderr
     * @param (callable(): void)|null $onEnd
     */
    private function spawn(
        array $argv,
        Deadline $deadline,
        array $environment,
        ?string $stdin,
        ?callable $cancelled,
        ?callable $onStdout,
        ?callable $onStderr,
        ?callable $onEnd = null,
        bool $reserved = false,
    ): ChildProcess {
        $cwd = getcwd();
        $environment = ChildProcess::environment($argv, $environment);
        if ($reserved) {
            $this->check($deadline, $cancelled);
        } else {
            $this->budget->acquire($this, $stdin === null, $deadline, $cancelled, ChildProcess::requestBytes($argv, $environment));
        }
        try {
            $child = new ChildProcess(
                $this,
                $argv,
                $environment,
                $cwd === false ? null : $cwd,
                $stdin,
                $onStdout === null ? null : Closure::fromCallable($onStdout),
                $onStderr === null ? null : Closure::fromCallable($onStderr),
                $onEnd === null ? null : Closure::fromCallable($onEnd),
            );
        } catch (Throwable $failure) {
            if (!$reserved) {
                $this->budget->release($this, $stdin === null);
            }
            throw $failure;
        }
        $this->children[$child->pid] = $child;
        if (!$reserved) {
            $this->places[$child->pid] = $stdin === null;
        }

        return $child;
    }

    public function reaped(ChildProcess $child): void
    {
        $resident = $this->places[$child->pid] ?? null;
        unset($this->children[$child->pid], $this->places[$child->pid]);
        if ($resident !== null) {
            $this->budget->release($this, $resident);
        }
    }

    private function beginCommand(int $inputBytes): void
    {
        $this->assertOutsideCallback();
        $this->requireOpen(DispatchState::NotStarted);
        $this->reserveBytes($inputBytes);
        ++$this->commands;
    }

    private function endCommand(int $pendingBytes): void
    {
        $this->releaseBytes($pendingBytes);
        --$this->commands;
    }

    public function reserveBytes(int $bytes, DispatchState $dispatch = DispatchState::NotStarted): void
    {
        $this->budget->reserveBytes($bytes, $dispatch);
    }

    public function releaseBytes(int $bytes): void
    {
        $this->budget->releaseBytes($bytes);
    }

    public function reserveSubscription(): void
    {
        $this->budget->reserveSubscription();
    }

    public function releaseSubscription(): void
    {
        $this->budget->releaseSubscription();
    }

    public function close(): void
    {
        $this->assertOutsideCallback();
        if (!$this->closing) {
            $this->closing = true;
            try {
                foreach ($this->children as $child) {
                    try {
                        $child->close();
                    } catch (Throwable $failure) {
                        $this->closeFailure ??= $failure;
                    }
                }
                $end = Deadline::afterSeconds(0.5);
                while ($this->commands > 0 && $end->remainingSeconds() > 0) {
                    $this->delay(min(0.005, $end->remainingSeconds()));
                }
                if ($this->commands > 0) {
                    $this->closeFailure ??= new EndpointUnavailable('Cleanup expired while an application callback was suspended.', DispatchState::Started);
                }
            } finally {
                $this->closed = true;
            }
        }
        while (!$this->closed) {
            $this->delay(0.001);
        }
        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }
    }
}
