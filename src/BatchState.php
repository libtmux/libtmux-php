<?php

declare(strict_types=1);

namespace LibTmux;

/** How far one command of a batch got. An `Unknown` command may have run, so inspect tmux before repeating it. */
enum BatchState: string
{
    /** The command succeeded. The item holds its result. */
    case Completed = 'completed';
    /** tmux reported an error, or the target or its daemon is gone. The batch stopped, and the item holds the exception. */
    case Failed = 'failed';
    /** The command was not sent. Its own error, or the error of an earlier item, says why. */
    case Unstarted = 'unstarted';
    /** The command was started but its whole reply never arrived, so tmux may have run it. The batch stopped. */
    case Unknown = 'unknown';
}
