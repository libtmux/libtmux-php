<?php

declare(strict_types=1);

namespace LibTmux\Model;

use UnexpectedValueException;

final readonly class Geometry
{
    public function __construct(
        public int $width,
        public int $height,
        public int $left,
        public int $top,
    ) {
        if ($width < 1 || $height < 1) {
            throw new UnexpectedValueException('A pane or layout cell requires positive dimensions.');
        }
    }
}
