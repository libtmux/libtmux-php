<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Exception\StaleReference;
use LibTmux\Format\Records;
use LibTmux\Model\Pane;
use LibTmux\Query\PaneQuery;
use LibTmux\Query\QueryPlan;
use LibTmux\Query\Selection;
use LibTmux\Transport\Deadline;

/** @internal */
trait PlansQueries
{
    /**
     * Prepare a pane query. The query reads the server when {@link PaneQuery::fetch()} is called.
     *
     * @example ../examples/query-plan.php
     */
    public function queryPanes(): PaneQuery
    {
        return new PaneQuery($this->fetchPanes(...));
    }

    /**
     * @param (callable(): bool)|null $cancelled
     * @return Selection<Pane>
     */
    private function fetchPanes(QueryPlan $plan, Deadline $deadline, ?callable $cancelled): Selection
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $snapshot = $this->snapshot($deadline, $cancelled);
            $panes = $snapshot->panes();
            if ($panes->exists() && $plan->nativePredicate !== null && $plan->nativeExpression !== null) {
                $identity = $this->observeDaemon($deadline, $cancelled);
                if ($identity->generation !== $snapshot->generation) {
                    continue;
                }
                $records = new Records(1, release: $identity->release);
                try {
                    $records->feed($this->listing(['list-panes', '-a', '-f', $plan->nativePredicate, '-F', '"#{q:pane_id}"'], $identity, $deadline, $cancelled));
                } catch (StaleReference) {
                    continue;
                } catch (CommandFailed $failure) {
                    if (!self::isMissingListingTarget($failure)) {
                        throw $failure;
                    }
                    continue;
                }
                $ids = array_column($records->finish(), 0);
                $expected = [];
                foreach ($snapshot->paneRows() as $row) {
                    if ($plan->nativeExpression->matches($row->pane)) {
                        $expected[] = $row->pane->id->value;
                    }
                }
                if ($expected !== $ids) {
                    continue;
                }
                $candidates = array_fill_keys($ids, true);
                $panes = $panes->filter(static fn(Pane $pane): bool => isset($candidates[$pane->id->value]));
            }
            $remainder = $plan->localRemainder;

            return $remainder === null ? $panes : $panes->filter($remainder->matches(...));
        }

        throw new IncompleteSnapshot('Native pane candidates changed during capture.');
    }
}
