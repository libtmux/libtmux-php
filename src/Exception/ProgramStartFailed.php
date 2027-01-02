<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use Closure;
use LibTmux\ProgramJob;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use Throwable;

/**
 * A private job may still exist. Reconcile this operation before trying to launch another.
 * Until then it keeps its place among the six open jobs that one server handle has room for.
 */
final class ProgramStartFailed extends TransportFailure
{
    /**
     * @internal
     * @param string $operationToken Identifies the launch. Its private session is named `libtmux-job-<token>`.
     * @param DispatchState $staging How far tmux got with creating the private session.
     * @param DispatchState $program How far the program got. `NotStarted` means that it was not released to run.
     * @param Closure(Deadline, (callable(): bool)|null): ?ProgramJob $recovery
     */
    public function __construct(
        public readonly string $operationToken,
        public readonly DispatchState $staging,
        public readonly DispatchState $program,
        private readonly Closure $recovery,
        Throwable $cause,
    ) {
        parent::__construct('Cannot confirm the job start. ' . $cause->getMessage(), DispatchState::Started, previous: $cause);
    }

    /**
     * Return the original job, or null when its program never started and its staging session is gone.
     * A released program may already have exited. Recovering never launches it again.
     * A daemon that has stopped took the session with it. If the program was released, close the returned job to end it.
     * Concurrent callers share the confirmed outcome. Each caller can stop waiting independently.
     *
     * A call that throws can be repeated. It keeps throwing once another client has changed the job's pane, window or session.
     * Closing the server then removes what is left, with every other session on it.
     *
     * @param Deadline $deadline When the call must finish.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws self Recovery stopped or the original operation still cannot be proved. Keep its token and both dispatch states.
     */
    public function recover(Deadline $deadline, ?callable $cancelled = null): ?ProgramJob
    {
        return ($this->recovery)($deadline, $cancelled);
    }
}
