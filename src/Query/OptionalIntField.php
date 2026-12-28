<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A whole number that can be absent, such as the exit status of a pane.
 *
 * @template T of Observation
 * @extends IntField<T>
 */
final readonly class OptionalIntField extends IntField
{
    /** @return Filter<T> */
    public function isNull(): Filter
    {
        return $this->test('is_null', []);
    }
}
