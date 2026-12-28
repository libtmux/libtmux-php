<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A relation to several objects, such as the panes of a window. Test whether any, all or none of them match a filter.
 *
 * @template T of Observation
 * @template C of Observation
 */
final readonly class ManyField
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
    public function any(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'any', $predicate->expression));
    }

    /**
     * @param Filter<C> $predicate
     * @return Filter<T>
     */
    public function all(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'all', $predicate->expression));
    }

    /**
     * @param Filter<C> $predicate
     * @return Filter<T>
     */
    public function none(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'none', $predicate->expression));
    }
}
