<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;
use RuntimeException;
use Throwable;

/** The transport lost or refused a command. Its dispatch state records whether an effect may already have occurred. */
class TransportFailure extends RuntimeException
{
    /**
     * A custom {@link \LibTmux\Transport\CommandRunner} throws this when it cannot send a command or loses its reply.
     *
     * @param DispatchState $dispatch How far the command got, which tells you whether it may have taken effect.
     * @param ?int $exitCode The exit code of the process that ran the command, or null when none was observed.
     * @param ?int $terminationSignal The number of the signal that ended the process, or null when none was observed.
     */
    public function __construct(
        string $message,
        public readonly DispatchState $dispatch = DispatchState::NotStarted,
        public readonly ?int $exitCode = null,
        public readonly ?int $terminationSignal = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
