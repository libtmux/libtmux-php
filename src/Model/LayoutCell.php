<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A cell of a window layout. It holds a pane, or the cells that share its space. */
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
