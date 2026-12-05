<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;
use RuntimeException;

/** The transport lost or refused a command. Its dispatch state records whether an effect may already have occurred. */
class TransportFailure extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly DispatchState $dispatch = DispatchState::NotStarted,
        public readonly ?int $exitCode = null,
        public readonly ?int $terminationSignal = null,
    ) {
        parent::__construct($message);
    }
}
