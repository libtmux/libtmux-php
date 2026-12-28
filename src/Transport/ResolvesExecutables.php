<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\EndpointUnavailable;

/** @internal */
trait ResolvesExecutables
{
    /**
     * Check that the executable exists and can be run, without starting it. Otherwise throw
     * {@link EndpointUnavailable}. A name without a slash is looked up on `PATH`.
     */
    public function requireExecutable(string $executable): void
    {
        $environment = ChildProcess::environment([$executable], []);
        $cwd = getcwd();
        if (ChildProcess::findExecutable($executable, $environment['PATH'] ?? null, $cwd === false ? null : $cwd) !== null) {
            return;
        }
        if (str_contains($executable, '/')) {
            throw new EndpointUnavailable("The tmux executable '$executable' is missing or cannot be executed.");
        }
        throw new EndpointUnavailable("The tmux executable '$executable' was not found on PATH.");
    }
}
