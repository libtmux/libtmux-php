<?php

declare(strict_types=1);

namespace LibTmux\Model;

use InvalidArgumentException;
use LibTmux\Format\Scalar;
use Stringable;
use UnexpectedValueException;

/** A checked tmux ID: a prefix character and a number, such as `%1`. */
abstract readonly class Id implements Stringable
{
    protected const string PREFIX = '';

    final public function __construct(public string $value)
    {
        if ($value === '' || $value[0] !== static::PREFIX) {
            throw new InvalidArgumentException('Expected an ID starting with ' . static::PREFIX . '.');
        }
        try {
            Scalar::integer(substr($value, 1));
        } catch (UnexpectedValueException $failure) {
            throw new InvalidArgumentException('Expected a canonical tmux ID.', previous: $failure);
        }
    }

    final public function __toString(): string
    {
        return $this->value;
    }
}
