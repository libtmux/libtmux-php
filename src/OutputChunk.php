<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Model\PaneId;

/** A binary fragment from one pane on the current control attachment. */
final readonly class OutputChunk
{
    public function __construct(public PaneId $paneId, public string $bytes) {}
}
