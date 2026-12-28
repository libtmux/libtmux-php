<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Observation;

/**
 * A field that holds text.
 *
 * @template T of Observation
 * @extends Field<T>
 */
final readonly class TextField extends Field
{
    /** @return Filter<T> */
    public function eq(string $value): Filter
    {
        return $this->test('eq', [$value]);
    }

    /** @return Filter<T> */
    public function in(string ...$values): Filter
    {
        return $this->test('in', array_values($values));
    }

    /** @return Filter<T> */
    public function contains(string $value): Filter
    {
        return $this->test('contains', [$value]);
    }

    /**
     * Match a byte prefix in the local observation.
     *
     * @return Filter<T>
     * @see FilterCodec::encode()
     */
    public function startsWith(string $value): Filter
    {
        return $this->test('starts_with', [$value]);
    }

    /** @return Filter<T> */
    public function endsWith(string $value): Filter
    {
        return $this->test('ends_with', [$value]);
    }

    /**
     * Apply the supplied PCRE pattern to the local observation.
     *
     * @return Filter<T>
     * @see FilterCodec::encode()
     */
    public function matches(PcrePattern $pattern): Filter
    {
        return $this->test('pcre', [], $pattern);
    }
}
