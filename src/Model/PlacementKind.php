<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** Whether a pane is tiled or floating. */
enum PlacementKind: string
{
    case Tiled = 'tiled';
    case Floating = 'floating';
}
