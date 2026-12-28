<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * The base of the fields that a filter compares.
 *
 * @template T of Observation
 */
abstract readonly class Field
{
    /**
     * Created by the field catalogues, such as {@link PaneFields}.
     *
     * @param class-string<T> $model
     */
    public function __construct(protected string $model, protected string $token) {}

    /**
     * @param list<string|int|bool> $values
     * @return Filter<T>
     */
    protected function test(string $operator, array $values, ?PcrePattern $pattern = null): Filter
    {
        return new Filter($this->model, Expression::scalar($this->model, $this->token, $operator, $values, $pattern));
    }
}
