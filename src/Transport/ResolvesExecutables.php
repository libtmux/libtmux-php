<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\EndpointUnavailable;

/** @internal */
trait ResolvesExecutables
{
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
