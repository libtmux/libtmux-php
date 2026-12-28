<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Model\Id;
use LibTmux\Model\Observation;

/**
 * A tmux ID that can be absent, such as the session of a client.
 *
 * @template T of Observation
 * @template I of Id
 * @extends IdField<T, I>
 */
final readonly class OptionalIdField extends IdField
{
    /** @return Filter<T> */
    public function isNull(): Filter
    {
        return $this->test('is_null', []);
    }
}
