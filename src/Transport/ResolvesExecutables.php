<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\EndpointUnavailable;

/** @internal */
trait ResolvesExecutables
{
    public function requireExecutable(string $executable): void
    {
        clearstatcache();
        if (str_contains($executable, '/')) {
            if (!is_file($executable) || !is_executable($executable)) {
                throw new EndpointUnavailable("The tmux executable '$executable' is missing or cannot be executed.");
            }

            return;
        }
        $path = getenv('PATH');
        foreach (explode(PATH_SEPARATOR, $path === false ? '/bin:/usr/bin' : $path) as $directory) {
            $file = ($directory === '' ? '.' : $directory) . '/' . $executable;
            if (is_file($file) && is_executable($file)) {
                return;
            }
        }

        throw new EndpointUnavailable("The tmux executable '$executable' was not found on PATH.");
    }
}
