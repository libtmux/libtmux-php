<?php

declare(strict_types=1);

namespace LibTmux\Query;

use InvalidArgumentException;
use RuntimeException;

/** A PCRE pattern with its delimiters, checked when you create it. */
final readonly class PcrePattern
{
    public function __construct(public string $pattern)
    {
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('Invalid PCRE pattern: ' . preg_last_error_msg());
        }
    }

    public function matches(string $bytes): bool
    {
        $matched = preg_match($this->pattern, $bytes);
        if ($matched === false) {
            throw new RuntimeException('PCRE evaluation failed: ' . preg_last_error_msg());
        }

        return $matched === 1;
    }
}
