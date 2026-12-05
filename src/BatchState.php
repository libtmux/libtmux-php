<?php

declare(strict_types=1);

namespace LibTmux;

enum BatchState: string
{
    case Completed = 'completed';
    case Failed = 'failed';
    case Unstarted = 'unstarted';
    case Unknown = 'unknown';
}
