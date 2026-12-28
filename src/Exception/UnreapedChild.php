<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;

/** Cleanup reached its deadline while a child process was still running. */
final class UnreapedChild extends TransportFailure
{
    public function __construct(public readonly int $pid)
    {
        parent::__construct("Cleanup expired while direct child $pid was still running.", DispatchState::Started);
    }
}
