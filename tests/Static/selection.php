<?php

declare(strict_types=1);

namespace LibTmux\Tests\StaticTypes;

use LibTmux\Model\Pane;
use LibTmux\Query\PaneFields;
use LibTmux\Query\Selection;

use function PHPStan\Testing\assertType;

/** @param Selection<Pane> $rows */
function selectionTypes(Selection $rows): void
{
    $wide = $rows->matching(PaneFields::width()->gte(60));
    assertType(Pane::class, $wide->one());
    assertType('LibTmux\Model\Pane|null', $wide->first());
    assertType('list<string>', $wide->map(static fn(Pane $pane): string => $pane->title));
}
