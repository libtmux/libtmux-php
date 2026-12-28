<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Model\SessionId;

/** The ID of a new session and its first pane, ready for input. */
final readonly class SessionTarget
{
    public function __construct(public SessionId $id, public PaneTarget $pane) {}
}
