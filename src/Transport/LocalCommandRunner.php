<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** @internal The runner launches argv in the local executable namespace. */
interface LocalCommandRunner extends CommandRunner
{
    public function requireExecutable(string $executable): void;
}
