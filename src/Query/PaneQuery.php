<?php

declare(strict_types=1);

namespace LibTmux\Query;

use Closure;
use InvalidArgumentException;
use LibTmux\Exception\UnsupportedPushdown;
use LibTmux\Model\Pane;
use LibTmux\Transport\Deadline;

/** A query for panes that contacts tmux only when you call {@link self::fetch()}. */
final readonly class PaneQuery
{
    /**
     * @internal
     * @param Closure(QueryPlan, Deadline, (callable(): bool)|null): Selection<Pane> $execute
     * @param Filter<Pane>|null $filter
     */
    public function __construct(private Closure $execute, private ?Filter $filter = null) {}

    /**
     * Add a pane predicate to the existing query. Repeated calls combine predicates with AND.
     *
     * @param Filter<Pane> $filter The condition that each pane must meet.
     */
    public function matching(Filter $filter): self
    {
        if ($filter->model !== Pane::class) {
            throw new InvalidArgumentException('A pane query requires a pane filter.');
        }

        return new self($this->execute, $this->filter === null ? $filter : $this->filter->and($filter));
    }

    /**
     * Describe the native predicate, local remainder and required projection before issuing any commands.
     *
     * @param Pushdown $policy Whether tmux or PHP evaluates the filter.
     * @example ../../examples/query-plan.php
     */
    public function explain(Pushdown $policy = Pushdown::Auto): QueryPlan
    {
        return QueryPlan::forPanes($this->filter, $policy);
    }

    /**
     * Capture a full server snapshot and return the matching physical panes.
     *
     * When the snapshot contains panes and the plan has a native predicate,
     * fetch checks a separate tmux candidate listing against the snapshot's
     * pane rows in order. Changed candidates or a missing current target can
     * trigger a fresh query attempt. Up to three query attempts share the deadline.
     * If the last session disappears, a stable empty recapture returns an empty selection.
     *
     * @param Pushdown $policy Whether tmux or PHP evaluates the filter.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @return Selection<Pane>
     * @throws UnsupportedPushdown Inspect {@link self::explain()} or allow automatic fallback.
     * @throws \LibTmux\Exception\IncompleteSnapshot The snapshot or native candidate check could not stabilize within its attempt limit.
     * @throws \LibTmux\Exception\CommandFailed Inspect {@link \LibTmux\Exception\CommandFailed::diagnostics()} for tmux diagnostics.
     * @throws \LibTmux\Exception\EndpointUnavailable No tmux server is running at the endpoint.
     * @throws \LibTmux\Exception\TransportFailure tmux did not answer, or the call was cancelled or ran out of time.
     * @phpstan-impure
     */
    public function fetch(Pushdown $policy = Pushdown::Auto, ?Deadline $deadline = null, ?callable $cancelled = null): Selection
    {
        $plan = $this->explain($policy);
        if ($policy === Pushdown::Require && !$plan->eligible) {
            throw new UnsupportedPushdown(implode(' ', $plan->reasons));
        }

        return ($this->execute)($plan, $deadline ?? Deadline::afterSeconds(5), $cancelled);
    }
}
