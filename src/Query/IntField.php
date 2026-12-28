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
    /**
     * Match when the number is equal to this value.
     *
     * @param int $value The value to compare with.
     * @return Filter<T>
     */
    public function eq(int $value): Filter
    {
        return $this->test('eq', [$value]);
    }

    /**
     * Match when the number is one of these values. With no values, nothing matches.
     *
     * @param int ...$values The values to accept.
     * @return Filter<T>
     */
    public function in(int ...$values): Filter
    {
        return $this->test('in', array_values($values));
    }

    /**
     * Match when the number is greater than this value.
     *
     * @param int $value The value to compare with.
     * @return Filter<T>
     */
    public function gt(int $value): Filter
    {
        return $this->test('gt', [$value]);
    }

    /**
     * Match when the number is greater than or equal to this value.
     *
     * @param int $value The value to compare with.
     * @return Filter<T>
     */
    public function gte(int $value): Filter
    {
        return $this->test('gte', [$value]);
    }

    /**
     * Match when the number is less than this value.
     *
     * @param int $value The value to compare with.
     * @return Filter<T>
     */
    public function lt(int $value): Filter
    {
        return $this->test('lt', [$value]);
    }

    /**
     * Match when the number is less than or equal to this value.
     *
     * @param int $value The value to compare with.
     * @return Filter<T>
     */
    public function lte(int $value): Filter
    {
        return $this->test('lte', [$value]);
    }

    /**
     * Match the inclusive lower and upper bounds. Rust V1 saves the two comparisons in a conjunction.
     *
     * @param int $lower The smallest value to accept.
     * @param int $upper The largest value to accept.
     * @return Filter<T>
     */
    public function between(int $lower, int $upper): Filter
    {
        return $this->gte($lower)->and($this->lte($upper));
    }
}
