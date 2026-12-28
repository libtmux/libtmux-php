<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Model\SessionId;

/** The ID of a new session and its first pane, ready for input. */
final readonly class SessionTarget
{
    /**
     * Created by {@link Server::newSession()}.
     *
     * @param SessionId $id The ID of the new session.
     * @param PaneTarget $pane The first pane of the session.
     */
    public function __construct(public SessionId $id, public PaneTarget $pane) {}
}
