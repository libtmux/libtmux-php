<?php

declare(strict_types=1);

namespace LibTmux\Query;

/**
 * Where a pane query is evaluated. `Auto` gives tmux the part it can evaluate, `Never` evaluates everything in PHP,
 * and `Require` throws unless tmux can evaluate the whole filter.
 */
enum Pushdown
{
    case Never;
    case Auto;
    case Require;
}
