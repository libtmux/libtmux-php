<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A pane ID, such as `%1`. */
final readonly class PaneId extends Id
{
    protected const string PREFIX = '%';
}
