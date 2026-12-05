<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Composer\InstalledVersions;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedFeature;
use Revolt\EventLoop;
use Throwable;

/** Runs direct argv commands on the application's Revolt event loop. */
final class RevoltRunner implements ScopedCommandRunner
{
    use ResolvesExecutables;

    /** @internal */
    public readonly ProcessScope $processes;

    public function __construct()
    {
        if (!class_exists(EventLoop::class) || !InstalledVersions::isInstalled('revolt/event-loop')
            || !str_starts_with(InstalledVersions::getVersion('revolt/event-loop') ?? '', '1.')) {
            throw new UnsupportedFeature('Install revolt/event-loop ^1 to use RevoltRunner.');
        }
        $this->processes = new ProcessScope(EventLoop::getDriver());
    }

    private function __clone()
    {
        $this->processes = new ProcessScope($this->processes->driver);
    }

    /** @internal Each server receives its own allowance on the same loop. */
    public function forHandle(): self
    {
        return clone $this;
    }

    public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult {
        $start = hrtime(true);
        $scope = $this->processes;
        $out = new CommandOutput('stdout', $output->stdoutLimit, $output->tailBytes, $output->onStdout, $scope);
        $err = new CommandOutput('stderr', $output->stderrLimit, $output->tailBytes, $output->onStderr, $scope);
        $size = strlen($stdin);
        $scope->beginCommand($size);
        $child = null;
        try {
            $child = $scope->spawn($argv, $deadline, $environment, $stdin, $cancelled, $out->receive(...), $err->receive(...));
            $child->wait($deadline, $cancelled);
            $exit = $child->exitCode();
            if ($exit === null) {
                throw new TransportFailure('The child exited without a status.', DispatchState::Started);
            }

            return new CommandResult($argv, $exit, $out->bytes, $err->bytes, (hrtime(true) - $start) / 1_000_000_000, $child->terminationSignal());
        } catch (Throwable $failure) {
            try {
                $child?->close();
            } catch (Throwable) {
                // Preserve the operation's first failure. An unreaped child stays with its handle.
            }
            throw $failure;
        } finally {
            $scope->endCommand($size + strlen($out->bytes) + strlen($err->bytes));
        }
    }
}
