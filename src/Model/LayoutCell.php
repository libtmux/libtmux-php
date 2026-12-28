<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A cell of a window layout. It holds a pane, or the cells that share its space. */
final readonly class LayoutCell
{
    /**
     * Created by {@link Layout::parse()}.
     *
     * @param string $type `pane`, `horizontal` for cells side by side, or `vertical` for cells above each other.
     * @param Geometry $geometry The size of the cell and its position in the window.
     * @param ?PaneId $paneId The pane in the cell, or null when the cell is split.
     * @param list<self> $children The cells inside a split. Empty for a pane.
     * @param ?int $z The stacking order of a floating pane, where 0 is the front. Null for a tiled pane or a split.
     */
    public function __construct(
        public string $type,
        public Geometry $geometry,
        public ?PaneId $paneId,
        public array $children = [],
        public ?int $z = null,
    ) {}
}
