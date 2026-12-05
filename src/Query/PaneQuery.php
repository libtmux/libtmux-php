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

    /** @param Filter<Pane> $filter */
    public function matching(Filter $filter): self
    {
        if ($filter->model !== Pane::class) {
            throw new InvalidArgumentException('A pane query requires a pane filter.');
        }

        return new self($this->execute, $this->filter === null ? $filter : $this->filter->and($filter));
    }

    public function explain(Pushdown $policy = Pushdown::Auto): QueryPlan
    {
        return QueryPlan::forPanes($this->filter, $policy);
    }

    /**
     * @param (callable(): bool)|null $cancelled
     * @return Selection<Pane>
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
