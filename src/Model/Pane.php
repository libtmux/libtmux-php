<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Support\TmuxVersion;
use LibTmux\Snapshot;

/** A pane, as one snapshot recorded it. Give its `ref` to {@link \LibTmux\Server::pane()} to send input or capture it. */
final readonly class Pane extends Observation
{
    /** The pane's ID. tmux keeps it for the life of the pane. */
    public PaneId $id;
    /** The ID of the window that holds the pane. */
    public WindowId $windowId;
    /** A reference to this pane on this tmux server, for {@link \LibTmux\Server::pane()}. */
    public PaneRef $ref;
    /** The width of the pane in columns. */
    public int $width;
    /** The height of the pane in rows. */
    public int $height;
    /** Whether the pane is the active pane of its window. */
    public bool $active;
    /** Whether the pane's program has exited while tmux kept the pane open. */
    public bool $dead;
    /** The pane's title. The program in the pane can change it. */
    public string $title;
    /** The program in the foreground of the pane. When tmux cannot tell, the program that the pane was started with. */
    public string $currentCommand;
    /** Where the pane is in its window. The library reads floating panes on tmux 3.8 and later. */
    public TiledPlacement|FloatingPlacement $placement;

    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->id = new PaneId($this->text('pane_id'));
        $this->windowId = new WindowId($this->text('window_id'));
        $this->ref = new PaneRef($this->id, $snapshot->origin, $snapshot->generation, $snapshot->leaseId);
        $this->width = $this->integer('pane_width');
        $this->height = $this->integer('pane_height');
        $this->active = $this->boolean('pane_active');
        $this->dead = $this->boolean('pane_dead');
        $this->title = $this->text('pane_title');
        $this->currentCommand = $this->text('pane_current_command');
        $geometry = new Geometry($this->width, $this->height, $this->integer('pane_left'), $this->integer('pane_top'));
        $this->placement = TmuxVersion::atLeast($snapshot->release, '3.8') && $this->boolean('pane_floating_flag')
            ? new FloatingPlacement($geometry, $this->boolean('pane_modal_flag'), $this->integer('pane_z'))
            : new TiledPlacement($geometry);
    }

    /** Return whether the pane is tiled or floating. */
    public function placementKind(): PlacementKind
    {
        return $this->placement instanceof FloatingPlacement ? PlacementKind::Floating : PlacementKind::Tiled;
    }

    /**
     * Look up this pane's physical window in the same snapshot.
     *
     * @see Snapshot::windowById()
     */
    public function window(): Window
    {
        return $this->snapshot->windowById($this->windowId);
    }
}
