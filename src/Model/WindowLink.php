<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Snapshot;

/** A window at one index of one session. A window linked to two sessions has two links. */
final readonly class WindowLink extends Observation
{
    public WindowId $windowId;
    public SessionId $sessionId;
    public int $index;
    public bool $active;

    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->windowId = new WindowId($this->text('window_id'));
        $this->sessionId = new SessionId($this->text('session_id'));
        $this->index = $this->integer('window_index');
        $this->active = $this->boolean('window_active');
    }

    public function window(): Window
    {
        return $this->snapshot->windowById($this->windowId);
    }

    public function session(): Session
    {
        return $this->snapshot->sessionById($this->sessionId);
    }
}
