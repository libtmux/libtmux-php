<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** The position of a floating pane: its geometry, its stacking order and whether it is modal. */
final readonly class FloatingPlacement
{
    /**
     * Created by {@link \LibTmux\Server::snapshot()} for each floating pane.
     *
     * @param Geometry $geometry The size of the pane and its position in the window.
     * @param bool $modal Whether the pane is modal. tmux keeps a modal pane active and blocks the other panes.
     * @param int $z The stacking order among floating panes, where 0 is the front.
     */
    public function __construct(public Geometry $geometry, public bool $modal, public int $z) {}
}
