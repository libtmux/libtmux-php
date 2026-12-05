<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class PaneRow
{
    public function __construct(public WindowLink $link, public Pane $pane) {}
}
