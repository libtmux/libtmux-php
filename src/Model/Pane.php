<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Support\TmuxVersion;
use LibTmux\Snapshot;

/** A pane, as one snapshot recorded it. Give its `ref` to {@link \LibTmux\Server::pane()} to send input or capture it. */
final readonly class Pane extends Observation
{
    public PaneId $id;
    public WindowId $windowId;
    public PaneRef $ref;
    public int $width;
    public int $height;
    public bool $active;
    public bool $dead;
    public string $title;
    public string $currentCommand;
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
