<?php

declare(strict_types=1);

namespace LibTmux\Format;

use UnexpectedValueException;

/** @internal */
final class Scalar
{
    public static function integer(string $bytes, bool $signed = false): int
    {
        $digits = $signed ? '/\A(?:0|-?[1-9][0-9]*)\z/D' : '/\A(?:0|[1-9][0-9]*)\z/D';
        if (preg_match($digits, $bytes) !== 1 || (string) (int) $bytes !== $bytes) {
            throw new UnexpectedValueException('Expected a canonical integer within the PHP integer range.');
        }

        return (int) $bytes;
    }

    public static function boolean(string $bytes): bool
    {
        return match ($bytes) {
            '0' => false,
            '1' => true,
            default => throw new UnexpectedValueException('Expected native boolean 0 or 1.'),
        };
    }
}
