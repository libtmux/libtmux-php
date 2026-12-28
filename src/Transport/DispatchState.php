<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** How far a command got before a failure. After `Started` it may have taken effect, so inspect tmux before repeating it. */
enum DispatchState
{
    case NotStarted;
    case Started;
    case Replied;
}
