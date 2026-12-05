<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LengthException;

/** @internal */
final class CommandEncoding
{
    // The native ordinary client's imsg also carries a header and the argument count.
    public const int MAX_COMMAND_BYTES = 15_000;

    /** @param non-empty-list<string> $arguments */
    public static function branch(array $arguments): string
    {
        $words = [];
        $length = 0;
        foreach ($arguments as $argument) {
            if (str_contains($argument, "\0")) {
                throw new InvalidArgumentException('A tmux command operand contains a NUL byte.');
            }
            $length += 4 * strlen($argument) + 3;
            if ($length > self::MAX_COMMAND_BYTES) {
                throw new LengthException('The encoded tmux command exceeds its size limit.');
            }
            $word = '"';
            for ($i = 0; $i < strlen($argument); ++$i) {
                $word .= sprintf('\\%03o', ord($argument[$i]));
            }
            $words[] = $word . '"';
        }

        return implode(' ', $words);
    }

    public static function formatLiteral(string $bytes): string
    {
        return str_replace('#', '#{a:35}', $bytes);
    }
}
