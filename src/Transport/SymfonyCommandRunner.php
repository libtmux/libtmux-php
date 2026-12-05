<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\TransportFailure;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;

final class SymfonyCommandRunner implements ScopedCommandRunner
{
    use ResolvesExecutables;

    /** @internal */
    public readonly ProcessScope $processes;

    public function __construct()
    {
        $this->processes = new ProcessScope();
    }

    /** @internal */
    public function forHandle(): self
    {
        return new self();
    }

    public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult {
        $environment += ChildProcess::environment($argv, $environment);
        $start = hrtime(true);
        $dispatch = DispatchState::NotStarted;
        $process = new Process($argv, env: $environment, input: $stdin, timeout: null);
        $process->disableOutput();
        $scope = $this->processes;
        $stdout = new CommandOutput('stdout', $output->stdoutLimit, $output->tailBytes, $output->onStdout, $scope);
        $stderr = new CommandOutput('stderr', $output->stderrLimit, $output->tailBytes, $output->onStderr, $scope);
        $failure = null;
        $receive = static function (string $type, string $bytes) use ($scope, $stdout, $stderr, &$failure): void {
            if ($failure !== null) {
                return;
            }
            try {
                $pipe = $type === Process::OUT ? $stdout : $stderr;
                $scope->invoke(static fn() => $pipe->receive($bytes));
            } catch (Throwable $error) {
                $failure = $error;
            }
        };

        $size = strlen($stdin);
        $scope->beginCommand($size);
        $admitted = false;
        try {
            $scope->acquireFinite($deadline, $cancelled, ChildProcess::requestBytes($argv, $environment));
            $admitted = true;
            try {
                $process->start($receive);
            } catch (ExceptionInterface) {
                throw new TransportFailure('The child process could not be started.');
            }
            $dispatch = DispatchState::Started;
            do {
                try {
                    $running = $process->isRunning();
                } catch (ExceptionInterface) {
                    throw new TransportFailure('The child process could not be monitored.', $dispatch);
                }
                if ($failure !== null) {
                    throw $failure;
                }
                $scope->check($deadline, $cancelled, $dispatch);
                if ($running) {
                    $scope->delay(min(0.001, $deadline->remainingSeconds()));
                }
            } while ($running);
            $status = $process->getExitCode();
            if ($status === null || $status < 0) {
                throw new TransportFailure('The child exited without an available wait status.', $dispatch);
            }

            return new CommandResult($argv, $status, $stdout->bytes, $stderr->bytes, (hrtime(true) - $start) / 1_000_000_000, $process->hasBeenSignaled() ? $process->getTermSignal() : null);
        } finally {
            try {
                $process->stop(0.25);
            } finally {
                if ($admitted) {
                    $scope->releaseFinite();
                }
                $scope->endCommand($size + strlen($stdout->bytes) + strlen($stderr->bytes));
            }
        }
    }
}
