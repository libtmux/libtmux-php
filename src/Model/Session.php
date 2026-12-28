<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Query\Selection;
use LibTmux\Snapshot;

/** A session, as one snapshot recorded it. */
final readonly class Session extends Observation
{
    /** The session's ID. tmux keeps it for the life of the session. */
    public SessionId $id;
    /** A reference to this session on this tmux server, for {@link \LibTmux\Server::linkObservedWindow()}. */
    public SessionRef $ref;
    /** The session's name when the snapshot was taken. */
    public string $name;

    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->id = new SessionId($this->text('session_id'));
        $this->ref = new SessionRef($this->id, $snapshot->origin, $snapshot->generation, $snapshot->leaseId);
        $this->name = $this->text('session_name');
    }

    /**
     * Select pane occurrences on the window links of this observed session.
     *
     * @return Selection<PaneRow>
     * @see Snapshot::paneRows()
     */
    public function paneRows(): Selection
    {
        return $this->snapshot->paneRows()->filter(fn(PaneRow $row): bool => $row->link->sessionId->value === $this->id->value);
    }

    /**
     * Select the window occurrences in this session from the same snapshot.
     *
     * @return Selection<WindowLink>
     * @see Snapshot::windowLinks()
     */
    public function windowLinks(): Selection
    {
        return $this->snapshot->windowLinks()->filter(fn(WindowLink $link): bool => $link->sessionId->value === $this->id->value);
    }
}
