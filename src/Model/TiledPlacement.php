<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class TiledPlacement
{
    public function __construct(public Geometry $geometry) {}
}
