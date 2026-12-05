<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class FloatingPlacement
{
    public function __construct(public Geometry $geometry, public bool $modal, public int $z) {}
}
