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
    public function pane(PaneId|PaneRef $target): PaneTarget
    {
        if ($target instanceof PaneRef && $target->origin !== $this->origin()) {
            throw new WrongOrigin('The pane was observed at another endpoint.');
        }

        return new PaneTarget($target, function (array $arguments, Deadline $deadline, ?callable $cancelled) use ($target): ActionReply {
            $identity = $this->observeDaemon($deadline, $cancelled);
            if ($target instanceof PaneRef) {
                $this->requireObservedTarget($target->origin, $target->generation, $identity);
            }
            $id = $target instanceof PaneRef ? $target->id : $target;

            return new ActionReply($this->guardedCommand($arguments, $identity, $deadline, $cancelled, $id->value), $identity);
        }, $this->pane(...));
    }
}
