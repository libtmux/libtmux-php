<?php

declare(strict_types=1);

namespace LibTmux\Query;

use InvalidArgumentException;
use LibTmux\Model\Id;
use LibTmux\Model\Observation;

/**
 * A field that holds a tmux ID.
 *
 * @template T of Observation
 * @template I of Id
 * @extends Field<T>
 */
readonly class IdField extends Field
{
    /**
     * Created by the field catalogues, such as {@link PaneFields}.
     *
     * @param class-string<T> $model
     * @param class-string<I> $idType
     */
    public function __construct(string $model, string $token, private string $idType)
    {
        parent::__construct($model, $token);
    }

    /**
     * Match when the field holds this ID. An ID of another kind throws `InvalidArgumentException`.
     *
     * @param I $id The ID to compare with.
     * @return Filter<T>
     */
    public function eq(Id $id): Filter
    {
        return $this->test('eq', [$this->idValue($id)]);
    }

    /**
     * Match when the field holds one of these IDs. With no IDs, nothing matches.
     * An ID of another kind throws `InvalidArgumentException`.
     *
     * @param I ...$ids The IDs to accept.
     * @return Filter<T>
     */
    public function in(Id ...$ids): Filter
    {
        return $this->test('in', array_map($this->idValue(...), array_values($ids)));
    }

    private function idValue(Id $id): string
    {
        if ($id::class !== $this->idType) {
            throw new InvalidArgumentException("Expected $this->idType for $this->token.");
        }

        return $id->value;
    }
}
