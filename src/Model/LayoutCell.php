<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class LayoutCell
{
    /** @param list<self> $children */
    public function __construct(
        public string $type,
        public Geometry $geometry,
        public ?PaneId $paneId,
        public array $children = [],
        public ?int $z = null,
    ) {}
}
