<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Model\SessionId;

final readonly class SessionTarget
{
    public function __construct(public SessionId $id, public PaneTarget $pane) {}
}
