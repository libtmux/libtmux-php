<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;

/** The tmux client replied with an unsuccessful status. Inspect {@link self::diagnostics()} for stdout and stderr. */
final class CommandFailed extends TransportFailure
{
    /** Created by {@link \LibTmux\Server} from an unsuccessful reply. */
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

    /**
     * Return what the failed command wrote to stdout and stderr.
     *
     * @return array{stdout: string, stderr: string}
     */
    public function diagnostics(): array
    {
        return ['stdout' => $this->stdout, 'stderr' => $this->stderr];
    }
}
