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
     * Created by the field catalogues, such as {@link PaneFields}.
     *
     * @param class-string<T> $model
     * @param class-string<C> $related The class of the related objects, which the filter must be for.
     */
    public function __construct(private string $model, private string $token, public string $related) {}

    /**
     * Match when at least one related object matches the filter.
     *
     * @param Filter<C> $predicate The filter for the related objects.
     * @return Filter<T>
     */
    public function any(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'any', $predicate->expression));
    }

    /**
     * Match when every related object matches the filter. It also matches when there are none.
     *
     * @param Filter<C> $predicate The filter for the related objects.
     * @return Filter<T>
     */
    public function all(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'all', $predicate->expression));
    }

    /**
     * Match when no related object matches the filter. It also matches when there are none.
     *
     * @param Filter<C> $predicate The filter for the related objects.
     * @return Filter<T>
     */
    public function none(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'none', $predicate->expression));
    }
}
