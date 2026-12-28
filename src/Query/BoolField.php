<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A field that is true or false.
 *
 * @template T of Observation
 * @extends Field<T>
 */
final readonly class BoolField extends Field
{
    /**
     * Match when the field has this value.
     *
     * @return Filter<T>
     */
    public function eq(bool $value): Filter
    {
        return $this->test('eq', [$value]);
    }

    /**
     * Match when the field has one of these values. With no values, nothing matches.
     *
     * @return Filter<T>
     */
    public function in(bool ...$values): Filter
    {
        return $this->test('in', array_values($values));
    }
}
