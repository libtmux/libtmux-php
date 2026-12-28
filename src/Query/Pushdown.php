<?php

declare(strict_types=1);

namespace LibTmux\Query;

/**
 * Where a pane query is evaluated. `Auto` gives tmux the part it can evaluate, `Never` evaluates everything in PHP,
 * and `Require` throws unless tmux can evaluate the whole filter.
 */
enum Pushdown
{
    /** PHP evaluates the whole filter. */
    case Never;
    /** tmux evaluates the filter, or the first conditions of an `and` that it supports. PHP evaluates the rest. */
    case Auto;
    /**
     * tmux evaluates the whole filter. If it cannot, the query throws `UnsupportedPushdown` before it contacts tmux.
     */
    case Require;
}
