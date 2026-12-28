<?php

declare(strict_types=1);

namespace LibTmux;

/** How far one command of a batch got. An `Unknown` command may have run, so inspect tmux before repeating it. */
enum BatchState: string
{
    case Completed = 'completed';
    case Failed = 'failed';
    case Unstarted = 'unstarted';
    case Unknown = 'unknown';
}
