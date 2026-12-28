<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** The position of a floating pane: its geometry, its stacking order and whether it is modal. */
final readonly class FloatingPlacement
{
    public function __construct(public Geometry $geometry, public bool $modal, public int $z) {}
}
