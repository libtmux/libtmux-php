<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Query\Selection;
use LibTmux\Snapshot;

final readonly class Session extends Observation
{
    public SessionId $id;
    public SessionRef $ref;
    public string $name;

    /** @param array<string, string|int|bool|null> $values */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->id = new SessionId($this->text('session_id'));
        $this->ref = new SessionRef($this->id, $snapshot->origin, $snapshot->generation, $snapshot->leaseId);
        $this->name = $this->text('session_name');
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
