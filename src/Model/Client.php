<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Snapshot;

/** A tmux client, as one snapshot recorded it. */
final readonly class Client extends Observation
{
    /** The path of the client's terminal, or `client-` and its process ID when it has no terminal. */
    public string $name;
    /** The path of the client's terminal, or an empty string when it has no terminal. */
    public string $tty;
    /** The process ID of the client. */
    public int $pid;
    /** When the client connected, in seconds since the Unix epoch. */
    public int $created;
    /** The session that the client is attached to, or null when it has none. */
    public ?SessionId $sessionId;

    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->name = $this->text('client_name');
        $this->tty = $this->text('client_tty');
        $this->pid = $this->integer('client_pid');
        $this->created = $this->integer('client_created');
        $id = $this->value('session_id');
        $this->sessionId = $id === null ? null : new SessionId($this->text('session_id'));
    }

    /**
     * Return the attached session from this snapshot, or null when the client has no session.
     *
     * @see Snapshot::sessionById()
     */
    public function session(): ?Session
    {
        $this->snapshot->requireComplete(self::class);

        return $this->sessionId === null ? null : $this->snapshot->sessionById($this->sessionId);
    }
}
