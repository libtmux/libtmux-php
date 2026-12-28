<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;

/** Shell source for tmux to run in a pane. */
final readonly class ShellCommand
{
    /**
     * Keep the source as written. Empty source or a NUL byte throws `InvalidArgumentException`.
     *
     * @param string $source The source that tmux gives to its `default-shell` with `-c`.
     */
    public function __construct(public string $source)
    {
        if ($source === '' || str_contains($source, "\0")) {
            throw new InvalidArgumentException('Shell source must be nonempty and contain no NUL.');
        }
    }
}
