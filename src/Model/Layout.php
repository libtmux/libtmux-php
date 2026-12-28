<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Format\LayoutParser;
use UnexpectedValueException;

/** A window layout: tmux's own string, and the tree of cells it describes. */
final readonly class Layout
{
    public ?LayoutCell $tiledRoot;
    /** @var list<LayoutCell> Floating cells from front to back. */
    public array $floating;

    public function __construct(public string $raw, public LayoutCell $root)
    {
        $floating = [];
        $this->tiledRoot = self::tiled($root, $floating);
        ksort($floating, SORT_NUMERIC);
        $this->floating = array_values($floating);
    }

    /**
     * Read tmux's checksummed layout. Enable modern syntax for floating cells on tmux 3.8.
     *
     * @example ../../examples/layout.php
     */
    public static function parse(string $bytes, bool $modern = false): self
    {
        return new self($bytes, (new LayoutParser())->parse($bytes, $modern));
    }

    /** @param array<int, LayoutCell> $floating */
    private static function tiled(LayoutCell $cell, array &$floating): ?LayoutCell
    {
        if ($cell->z !== null) {
            if (isset($floating[$cell->z])) {
                throw new UnexpectedValueException('Duplicate floating z-index in layout.');
            }
            $floating[$cell->z] = $cell;

            return null;
        }
        if ($cell->children === []) {
            return $cell;
        }
        $children = [];
        foreach ($cell->children as $child) {
            $tile = self::tiled($child, $floating);
            if ($tile !== null) {
                $children[] = $tile;
            }
        }

        return count($children) <= 1 ? ($children[0] ?? null) : new LayoutCell($cell->type, $cell->geometry, null, $children);
    }
}
