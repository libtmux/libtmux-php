<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A pane where it appears in a session. A pane in a window linked twice has two rows. */
final readonly class PaneRow
{
    /**
     * Created by {@link \LibTmux\Server::snapshot()}.
     *
     * @param WindowLink $link The session and index at which the pane appears.
     * @param Pane $pane The pane. All rows of one pane hold the same object.
     */
    public function __construct(public WindowLink $link, public Pane $pane) {}
}
