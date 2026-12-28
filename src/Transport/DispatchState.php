<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** How far a command got before a failure. After `Started` it may have taken effect, so inspect tmux before repeating it. */
enum DispatchState
{
    /** The command was not sent, so it had no effect. */
    case NotStarted;
    /** The command was started but gave no complete reply, so it may have taken effect. */
    case Started;
    /** The command finished and replied. The reply can still be an error. */
    case Replied;
}
