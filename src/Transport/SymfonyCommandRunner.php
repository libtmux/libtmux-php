<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TransportFailure;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;

final class SymfonyCommandRunner implements LocalCommandRunner
{
    use ResolvesExecutables;

    public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult {
        foreach ($argv as $argument) {
            if (str_contains($argument, "\0")) {
                throw new InvalidArgumentException('An OS argument cannot contain a NUL byte.');
            }
        }
        foreach ($environment as $name => $value) {
            if ($name === '' || strpbrk($name, "=\0") !== false || ($value !== false && str_contains($value, "\0"))) {
                throw new InvalidArgumentException('Invalid child environment entry.');
            }
        }
        $deadline->check($cancelled);
        $start = hrtime(true);
        $dispatch = DispatchState::NotStarted;
        $process = new Process($argv, env: $environment, input: $stdin, timeout: null);
        $process->disableOutput();
        $buffers = [Process::OUT => '', Process::ERR => ''];
        $counts = [Process::OUT => 0, Process::ERR => 0];
        $failure = null;
        $receive = static function (string $type, string $bytes) use ($output, &$counts, &$buffers, &$failure): void {
            if ($failure !== null) {
                return;
            }
            $stdout = $type === Process::OUT;
            $limit = $stdout ? $output->stdoutLimit : $output->stderrLimit;
            $counts[$type] += strlen($bytes);
            if ($counts[$type] > $limit) {
                $failure = new OutputLimitExceeded(($stdout ? 'stdout' : 'stderr') . " exceeded its $limit-byte limit.", DispatchState::Started);

                return;
            }
            $consumer = $stdout ? $output->onStdout : $output->onStderr;
            if ($consumer === null) {
                $buffers[$type] .= $bytes;

                return;
            }
            if ($output->tailBytes > 0) {
                $buffers[$type] = substr($buffers[$type] . substr($bytes, -$output->tailBytes), -$output->tailBytes);
            }
            try {
                $consumer($bytes);
            } catch (Throwable $error) {
                $failure = $error;
            }
        };

        try {
            $process->start($receive);
            $dispatch = DispatchState::Started;
            do {
                $running = $process->isRunning();
                if ($failure !== null) {
                    throw $failure;
                }
                $deadline->check($cancelled, $dispatch);
                if ($running) {
                    usleep(1_000);
                }
            } while ($running);
            $status = $process->getExitCode();
            if ($status === null) {
                throw new TransportFailure('The child exited without a status.', $dispatch);
            }

            return new CommandResult($argv, $status, $buffers[Process::OUT], $buffers[Process::ERR], (hrtime(true) - $start) / 1_000_000_000, $process->hasBeenSignaled() ? $process->getTermSignal() : null);
        } catch (ExceptionInterface) {
            throw new TransportFailure('The child process could not be started or monitored.', $dispatch);
        } finally {
            // The cleanup allowance applies even when the caller's deadline has expired.
            $process->stop(0.25);
        }
    }
}
