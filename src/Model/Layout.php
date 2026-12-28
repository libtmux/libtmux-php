<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Format\LayoutParser;
use UnexpectedValueException;

/** A window layout: tmux's own string, and the tree of cells it describes. */
final readonly class Layout
{
    /**
     * The tree without its floating panes, or null when every pane floats.
     * A split that is left with one cell is replaced by that cell.
     */
    public ?LayoutCell $tiledRoot;
    /**
     * The cells of the floating panes, from front to back. Empty when every pane is tiled.
     *
     * @var list<LayoutCell>
     */
    public array $floating;

    /**
     * Created by {@link self::parse()}.
     *
     * @param string $raw The layout string that the tree was read from.
     * @param LayoutCell $root The outermost cell of the tree, with floating panes included.
     */
    public function __construct(public string $raw, public LayoutCell $root)
    {
        $floating = [];
        $this->tiledRoot = self::tiled($root, $floating);
        ksort($floating, SORT_NUMERIC);
        $this->floating = array_values($floating);
    }

    /**
     * Read a layout string, and check its checksum when it has one. Set `modern` for a layout that tmux 3.8 or later wrote.
     *
     * @param string $bytes The layout, as `window_layout` reports it.
     * @param bool $modern Also accept the format of tmux 3.8, which can hold floating panes.
     * @throws UnexpectedValueException The string is not a valid layout, or its checksum differs.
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
