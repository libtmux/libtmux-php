<?php

declare(strict_types=1);

namespace LibTmux;

use Closure;
use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;

/** A pane selected for an explicit operation on a server. */
final readonly class PaneTarget
{
    public PaneId $id;

    /**
     * @internal
     * @param Closure(non-empty-list<string>, Deadline, (callable(): bool)|null): CommandResult $dispatch
     */
    public function __construct(
        public PaneId|PaneRef $target,
        private Closure $dispatch,
    ) {
        $this->id = $target instanceof PaneRef ? $target->id : $target;
    }

    /** @param (callable(): bool)|null $cancelled */
    public function capture(bool $joinWrapped = false, ?Deadline $deadline = null, ?callable $cancelled = null): string
    {
        $options = $joinWrapped ? ['-J'] : [];

        return ($this->dispatch)(['capture-pane', '-p', ...$options, '-t', $this->id->value], $deadline ?? Deadline::afterSeconds(5), $cancelled)->stdout;
    }

}
