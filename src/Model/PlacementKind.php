<?php

declare(strict_types=1);

namespace LibTmux\Model;

enum PlacementKind: string
{
    case Tiled = 'tiled';
    case Floating = 'floating';
}
