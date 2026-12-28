<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** The position of a tiled pane in its window. */
final readonly class TiledPlacement
{
    public function __construct(public Geometry $geometry) {}
}
