<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Query\Selection;
use LibTmux\Snapshot;

final readonly class Window extends Observation
{
    public WindowId $id;
    public string $name;
    public Layout $layout;

    /** @param array<string, string|int|bool|null> $values */
    public function __construct(Snapshot $snapshot, array $values)
    {
        parent::__construct($snapshot, $values);
        $this->id = new WindowId($this->text('window_id'));
        $this->name = $this->text('window_name');
        $this->layout = Layout::parse($this->text('window_layout'), version_compare($snapshot->release, '3.8', '>='));
    }

    /** @return Selection<Pane> */
    public function panes(): Selection
    {
        return $this->snapshot->panes()->filter(fn(Pane $pane): bool => $pane->windowId->value === $this->id->value);
    }
}
