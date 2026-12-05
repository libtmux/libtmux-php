<?php

declare(strict_types=1);

namespace LibTmux\Query;

use Closure;
use InvalidArgumentException;
use LibTmux\Exception\UnsupportedPushdown;
use LibTmux\Model\Pane;
use LibTmux\Transport\Deadline;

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
     * @param Filter<Pane> $filter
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
     * @example ../../examples/query-plan.php
     */
    public function explain(Pushdown $policy = Pushdown::Auto): QueryPlan
    {
        return QueryPlan::forPanes($this->filter, $policy);
    }

    /**
     * Read matching physical panes from a fresh observation.
     *
     * @param (callable(): bool)|null $cancelled
     * @return Selection<Pane>
     * @throws UnsupportedPushdown Inspect {@link self::explain()} or allow automatic fallback.
     * @throws \LibTmux\Exception\IncompleteSnapshot Retry a query whose native candidates changed across capture attempts.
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
