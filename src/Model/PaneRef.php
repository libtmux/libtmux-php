<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A pane observed on a tmux endpoint. It is rejected after another daemon takes over the endpoint. */
final readonly class PaneRef
{
    public function __construct(public PaneId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
