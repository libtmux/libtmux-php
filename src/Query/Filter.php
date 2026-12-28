<?php

declare(strict_types=1);

namespace LibTmux\Query;

use InvalidArgumentException;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Observation;

/**
 * A reusable condition on one kind of snapshot object. Combine conditions with {@link self::and()}, {@link self::or()} and
 * {@link self::not()}, then select with {@link Selection::matching()}.
 *
 * @template T of object
 */
final readonly class Filter
{
    /**
     * @internal
     * @param class-string<T> $model The class of the objects that the filter tests.
     * @param Expression $expression The condition that {@link self::matches()} evaluates and {@link FilterCodec} saves.
     */
    public function __construct(public string $model, public Expression $expression)
    {
        if ($model !== $expression->model) {
            throw new InvalidArgumentException('Filter model differs from expression model.');
        }
    }

    /**
     * Match when every filter matches. With no filters, every object of the model matches.
     *
     * @template M of Observation
     * @param class-string<M> $model The class that the filters compare.
     * @param Filter<M> ...$filters The filters that must all match.
     * @return Filter<M>
     */
    public static function allOf(string $model, self ...$filters): self
    {
        Catalogue::fields($model);

        return new self($model, Expression::group($model, 'and', array_map(static fn(self $filter): Expression => $filter->expression, array_values($filters))));
    }

    /**
     * Match when at least one filter matches. With no filters, nothing matches.
     *
     * @template M of Observation
     * @param class-string<M> $model The class that the filters compare.
     * @param Filter<M> ...$filters The filters of which one must match.
     * @return Filter<M>
     */
    public static function anyOf(string $model, self ...$filters): self
    {
        Catalogue::fields($model);

        return new self($model, Expression::group($model, 'or', array_map(static fn(self $filter): Expression => $filter->expression, array_values($filters))));
    }

    /**
     * Match when this filter and all the others match.
     *
     * @param self<T> ...$others The filters that must match too.
     * @return self<T>
     */
    public function and(self ...$others): self
    {
        return $this->join('and', array_values($others));
    }

    /**
     * Match when this filter or any of the others matches.
     *
     * @param self<T> ...$others The filters that can match instead.
     * @return self<T>
     */
    public function or(self ...$others): self
    {
        return $this->join('or', array_values($others));
    }

    /**
     * Match the objects that this filter rejects.
     *
     * @return self<T>
     */
    public function not(): self
    {
        return new self($this->model, Expression::group($this->expression->model, 'not', [$this->expression]));
    }

    /**
     * @param list<self<T>> $others
     * @return self<T>
     */
    private function join(string $operator, array $others): self
    {
        $expressions = [$this->expression];
        foreach ($others as $other) {
            $expressions[] = $other->expression;
        }

        return new self($this->model, Expression::group($this->expression->model, $operator, $expressions));
    }

    /**
     * Return whether the object matches. An object of another class throws `InvalidArgumentException`.
     *
     * @param T $row An object from a snapshot.
     */
    public function matches(object $row): bool
    {
        if (!$row instanceof Observation) {
            throw new InvalidArgumentException('Declarative matching requires a tmux observation.');
        }

        return $this->expression->matches($row);
    }
}
