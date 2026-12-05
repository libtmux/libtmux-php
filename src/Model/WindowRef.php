<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A physical window observed on a tmux endpoint. */
final readonly class WindowRef
{
    public function __construct(public WindowId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
