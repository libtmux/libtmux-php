<?php

declare(strict_types=1);

namespace LibTmux\Query;

enum Pushdown
{
    case Never;
    case Auto;
    case Require;
}
