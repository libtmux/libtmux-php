<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;

/** Cleanup reached its deadline while a child process was still running. */
final class UnreapedChild extends TransportFailure
{
    /**
     * Created by the library when it closes a child process.
     *
     * @param int $pid The process ID of the child that was still running.
     */
    public function __construct(public readonly int $pid)
    {
        parent::__construct("Cleanup expired while direct child $pid was still running.", DispatchState::Started);
    }
}
