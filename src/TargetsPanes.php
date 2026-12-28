<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;
use LibTmux\Transport\ActionReply;
use LibTmux\Transport\Deadline;

/** @internal */
trait TargetsPanes
{
    /**
     * Bind a pane for operations. A numeric ID addresses the current daemon. An observed reference also checks its origin and generation.
     *
     * @param PaneId|PaneRef $target A pane ID, or the `ref` of a pane in a snapshot.
     * @throws WrongOrigin Use the server on which the pane was observed.
     * @example ../examples/recover-reference.php
     */
    public function pane(PaneId|PaneRef $target): PaneTarget
    {
        if ($target instanceof PaneRef) {
            $this->requireOrigin($target->origin);
        }

        return new PaneTarget($target, function (array $arguments, Deadline $deadline, ?callable $cancelled, bool $createsTarget = false) use ($target): ActionReply {
            $identity = match (true) {
                $target instanceof PaneRef => $this->observeReference($target, $deadline, $cancelled),
                $createsTarget => $this->observeTargetDaemon($deadline, $cancelled),
                default => $this->observeDaemon($deadline, $cancelled),
            };
            $id = $target instanceof PaneRef ? $target->id : $target;

            return new ActionReply($this->guardedCommand($arguments, $identity, $deadline, $cancelled, $id->value), $identity);
        }, $this->pane(...), $this->processes);
    }
}
