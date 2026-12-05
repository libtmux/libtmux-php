<?php

declare(strict_types=1);

namespace LibTmux\Transport;

enum DispatchState
{
    case NotStarted;
    case Started;
    case Replied;
}
