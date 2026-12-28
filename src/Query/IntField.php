<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A field that holds a whole number.
 *
 * @template T of Observation
 * @extends Field<T>
 */
readonly class IntField extends Field
{
    /** @return Filter<T> */
    public function eq(int $value): Filter
    {
        return $this->test('eq', [$value]);
    }

    /** @return Filter<T> */
    public function in(int ...$values): Filter
    {
        return $this->test('in', array_values($values));
    }

    /** @return Filter<T> */
    public function gt(int $value): Filter
    {
        return $this->test('gt', [$value]);
    }

    /** @return Filter<T> */
    public function gte(int $value): Filter
    {
        return $this->test('gte', [$value]);
    }

    /** @return Filter<T> */
    public function lt(int $value): Filter
    {
        return $this->test('lt', [$value]);
    }

    /** @return Filter<T> */
    public function lte(int $value): Filter
    {
        return $this->test('lte', [$value]);
    }

    /**
     * Match the inclusive lower and upper bounds. Rust V1 saves the two comparisons in a conjunction.
     *
     * @return Filter<T>
     */
    public function between(int $lower, int $upper): Filter
    {
        return $this->gte($lower)->and($this->lte($upper));
    }
}
