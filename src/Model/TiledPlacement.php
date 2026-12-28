<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** The position of a tiled pane in its window. */
final readonly class TiledPlacement
{
    /**
     * Created by {@link \LibTmux\Server::snapshot()} for each tiled pane.
     *
     * @param Geometry $geometry The size of the pane and its position in the window.
     */
    public function __construct(public Geometry $geometry) {}
}
