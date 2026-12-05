<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Format\LayoutParser;

final readonly class Layout
{
    public function __construct(public string $raw, public LayoutCell $root) {}

    public static function parse(string $bytes, bool $modern = false): self
    {
        return new self($bytes, (new LayoutParser())->parse($bytes, $modern));
    }
}
