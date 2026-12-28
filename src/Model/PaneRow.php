<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A pane where it appears in a session. A pane in a window linked twice has two rows. */
final readonly class PaneRow
{
    public function __construct(public WindowLink $link, public Pane $pane) {}
}
