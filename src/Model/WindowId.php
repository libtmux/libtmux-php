<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A window ID, such as `@1`. */
final readonly class WindowId extends Id
{
    protected const string PREFIX = '@';
}
