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
     * Created by the field catalogues, such as {@link PaneFields}.
     *
     * @param class-string<T> $model
     * @param class-string<C> $related The class of the related object, which the filter must be for.
     */
    public function __construct(private string $model, private string $token, public string $related) {}

    /**
     * Match when the related object matches the filter. An absent object never matches.
     *
     * @param Filter<C> $predicate The filter for the related object.
     * @return Filter<T>
     */
    public function is(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'is', $predicate->expression));
    }

    /**
     * Match when the related object does not match the filter, or is absent.
     *
     * @param Filter<C> $predicate The filter for the related object.
     * @return Filter<T>
     */
    public function isNot(Filter $predicate): Filter
    {
        return new Filter($this->model, Expression::relation($this->model, $this->token, 'is_not', $predicate->expression));
    }
}
