<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A relation to one object, such as the window of a pane. Test whether it matches a filter.
 *
 * @template T of Observation
 * @template C of Observation
 */
final readonly class OneField
{
    /**
     * @param class-string<T> $model
     * @param class-string<C> $related
     */
    public function __construct(private string $model, private string $token, public string $related) {}

    /**
     * @param Filter<C> $predicate
     * @return Filter<T>
     */
    public function is(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'is', $predicate->expression));
    }

    /**
     * @param Filter<C> $predicate
     * @return Filter<T>
     */
    public function isNot(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'is_not', $predicate->expression));
    }
}
