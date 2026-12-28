<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Pane;
use LibTmux\Model\PlacementKind;

/**
 * The placement of a pane: tiled or floating.
 *
 * @extends Field<Pane>
 */
final readonly class PlacementField extends Field
{
    /**
     * Match panes with this placement.
     *
     * @param PlacementKind $kind The placement to compare with.
     * @return Filter<Pane>
     */
    public function eq(PlacementKind $kind): Filter
    {
        return $this->test('eq', [$kind->value]);
    }

    /**
     * Match panes with one of these placements. With no placements, nothing matches.
     *
     * @param PlacementKind ...$kinds The placements to accept.
     * @return Filter<Pane>
     */
    public function in(PlacementKind ...$kinds): Filter
    {
        return $this->test('in', array_map(static fn(PlacementKind $kind): string => $kind->value, array_values($kinds)));
    }
}
