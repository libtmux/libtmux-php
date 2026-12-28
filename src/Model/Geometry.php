<?php

declare(strict_types=1);

namespace LibTmux\Model;

use UnexpectedValueException;

/** A width, a height and the position of the top-left corner, all in terminal cells. */
final readonly class Geometry
{
    /**
     * Created by {@link Layout::parse()} and {@link \LibTmux\Server::snapshot()}.
     *
     * @param int $width The number of columns, at least 1.
     * @param int $height The number of rows, at least 1.
     * @param int $left The column of the left edge in the window. The first column is 0.
     * @param int $top The row of the top edge in the window. The first row is 0.
     */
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
