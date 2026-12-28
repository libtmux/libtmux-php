<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Composer\InstalledVersions;
use LibTmux\Exception\UnsupportedFeature;
use Revolt\EventLoop;

/** Runs direct argv commands on the application's Revolt event loop. */
final class RevoltRunner implements ScopedCommandRunner
{
    use ResolvesExecutables;

    /** @internal */
    public readonly ProcessScope $processes;

    /** Use the current Revolt driver. Throws {@link UnsupportedFeature} unless `revolt/event-loop` 1.x is installed. */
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
        return $this->processes->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
    }
}
