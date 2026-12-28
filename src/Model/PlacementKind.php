<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** Whether a pane is tiled or floating. */
enum PlacementKind: string
{
    /** The pane shares the space of the window with the other tiled panes. */
    case Tiled = 'tiled';
    /** The pane lies on top of the tiled panes. The library reads this on tmux 3.8 and later. */
    case Floating = 'floating';
}
