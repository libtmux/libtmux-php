<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A session ID, such as `$1`. */
final readonly class SessionId extends Id
{
    protected const string PREFIX = '$';
}
