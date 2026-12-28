<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Query\Selection;
use LibTmux\Snapshot;
use LibTmux\Support\TmuxVersion;

/** A physical window, as one snapshot recorded it. Several sessions can show it through their window links. */
final readonly class Window extends Observation
{
    /** The window's ID. tmux keeps it for the life of the window. */
    public WindowId $id;
    /**
     * A reference to this window on this tmux server.
     *
     * @see \LibTmux\Server::linkObservedWindow()
     */
    public WindowRef $ref;
    /** The window's name when the snapshot was taken. */
    public string $name;
    /** How the window is split when no pane is zoomed. See {@link self::visibleLayout()} for what is on screen. */
    public Layout $layout;

    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->id = new WindowId($this->text('window_id'));
        $this->ref = new WindowRef($this->id, $snapshot->origin, $snapshot->generation, $snapshot->leaseId);
        $this->name = $this->text('window_name');
        $this->layout = Layout::parse($this->text('window_layout'), TmuxVersion::atLeast($snapshot->release, '3.8'));
    }

    /** Whether tmux zoomed a pane when the snapshot was taken. */
    public function zoomed(): bool
    {
        return $this->boolean('window_zoomed_flag');
    }

    /** Read the displayed layout, including the effect of a zoomed pane. */
    public function visibleLayout(): Layout
    {
        return Layout::parse($this->text('window_visible_layout'), TmuxVersion::atLeast($this->snapshot->release, '3.8'));
    }

    /**
     * Select the physical panes of this window from the same snapshot.
     *
     * @return Selection<Pane>
     * @see Snapshot::panes()
     */
    public function panes(): Selection
    {
        return $this->snapshot->panes()->filter(fn(Pane $pane): bool => $pane->windowId->value === $this->id->value);
    }
}
