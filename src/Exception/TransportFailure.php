<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;
use RuntimeException;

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
