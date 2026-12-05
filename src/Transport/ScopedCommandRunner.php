<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** @internal Binds finite commands and resident children to the same server handle. */
interface ScopedCommandRunner extends LocalCommandRunner
{
    public ProcessScope $processes { get; }

    public function forHandle(): self;
}
