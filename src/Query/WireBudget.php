<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Exception\UnrepresentableFilter;

/** @internal */
final class WireBudget
{
    private int $nodes = 0;
    private int $values = 0;
    private int $bytes = 0;

    public function node(string $path, int $depth): void
    {
        if ($depth > 24 || ++$this->nodes > 512) {
            throw new UnrepresentableFilter("$path: expression exceeds the depth or node limit.");
        }
    }

    public function operand(string $path, mixed $value): void
    {
        ++$this->values;
        $this->bytes += is_string($value) ? strlen($value) : 1;
        if ($this->values > 4096 || $this->bytes > 262144) {
            throw new UnrepresentableFilter("$path: operand budget exceeded.");
        }
    }
}
