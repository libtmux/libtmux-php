<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;

final class CommandFailed extends TransportFailure
{
    public function __construct(
        string $message,
        int $exitCode,
        private readonly string $stdout,
        private readonly string $stderr,
        ?int $terminationSignal = null,
        DispatchState $dispatch = DispatchState::Replied,
    ) {
        parent::__construct($message, $dispatch, $exitCode, $terminationSignal);
    }

    /** @return array{stdout: string, stderr: string} */
    public function diagnostics(): array
    {
        return ['stdout' => $this->stdout, 'stderr' => $this->stderr];
    }
}
