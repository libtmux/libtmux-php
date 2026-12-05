<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;

final readonly class ShellCommand
{
    public function __construct(public string $source)
    {
        if ($source === '' || str_contains($source, "\0")) {
            throw new InvalidArgumentException('Shell source must be nonempty and contain no NUL.');
        }
    }
}
