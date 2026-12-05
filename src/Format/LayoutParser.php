<?php

declare(strict_types=1);

namespace LibTmux\Format;

use LibTmux\Model\Geometry;
use LibTmux\Model\LayoutCell;
use LibTmux\Model\PaneId;
use stdClass;
use UnexpectedValueException;

/** @internal */
final class LayoutParser
{
    private int $offset = 0;

    /** @var array<string, true> */
    private array $panes = [];

    public function parse(string $input, bool $modern): LayoutCell
    {
        if (strlen($input) > 262144) {
            throw new UnexpectedValueException('Layout byte limit exceeded.');
        }
        if (str_starts_with($input, '{')) {
            if (!$modern) {
                throw new UnexpectedValueException('Version 2 layouts require tmux 3.8.');
            }
            $layout = CheckedJson::decode($input, depthLimit: 96);
            if (!$layout instanceof stdClass || ($layout->V ?? null) !== 2) {
                throw new UnexpectedValueException('Unknown layout version.');
            }

            return $this->modernCell($layout->L ?? null);
        }
        if (!preg_match('/\A([0-9a-f]{4}),/', $input, $match)) {
            throw new UnexpectedValueException('Expected a layout checksum.');
        }
        $bytes = substr($input, 5);
        $sum = 0;
        for ($i = 0, $length = strlen($bytes); $i < $length; ++$i) {
            $sum = ((($sum >> 1) | (($sum & 1) << 15)) + ord($bytes[$i])) & 65535;
        }
        if ($sum !== hexdec($match[1])) {
            throw new UnexpectedValueException('Layout checksum mismatch.');
        }
        $cell = $this->legacyCell($bytes, 0);
        if ($this->offset !== strlen($bytes)) {
            throw new UnexpectedValueException('Extra bytes after the layout tree.');
        }

        return $cell;
    }

    private function legacyCell(string $bytes, int $depth): LayoutCell
    {
        if ($depth >= 48 || preg_match('/\G([0-9]+)x([0-9]+),(-?[0-9]+),(-?[0-9]+)/', $bytes, $match, offset: $this->offset) !== 1) {
            throw new UnexpectedValueException('Invalid layout geometry at byte ' . $this->offset . '.');
        }
        $this->offset += strlen($match[0]);
        $geometry = new Geometry(Scalar::integer($match[1]), Scalar::integer($match[2]), Scalar::integer($match[3], true), Scalar::integer($match[4], true));
        $next = $bytes[$this->offset] ?? '';
        if ($next !== '{' && $next !== '[') {
            if (preg_match('/\G,([0-9]+)(?=[,}\]]|\z)/', $bytes, $leaf, offset: $this->offset) !== 1) {
                throw new UnexpectedValueException('Expected an observed pane ID at byte ' . $this->offset . '.');
            }
            $this->offset += strlen($leaf[0]);

            return new LayoutCell('pane', $geometry, $this->paneId('%' . $leaf[1]));
        }
        $end = $next === '{' ? '}' : ']';
        $children = [];
        do {
            ++$this->offset;
            $children[] = $this->legacyCell($bytes, $depth + 1);
        } while (($bytes[$this->offset] ?? '') === ',');
        if (($bytes[$this->offset] ?? '') !== $end || count($children) < 2) {
            throw new UnexpectedValueException('Invalid layout branch at byte ' . $this->offset . '.');
        }
        ++$this->offset;
        $horizontal = $next === '{';
        $extent = $horizontal ? $geometry->width : $geometry->height;
        $start = $horizontal ? $geometry->left : $geometry->top;
        $used = 0;
        foreach ($children as $index => $child) {
            $g = $child->geometry;
            $used += $index === 0 ? 0 : 1;
            if ($horizontal ? $g->height !== $geometry->height || $g->top !== $geometry->top
                : $g->width !== $geometry->width || $g->left !== $geometry->left) {
                throw new UnexpectedValueException('Layout child does not span the cross axis.');
            }
            $position = $horizontal ? $g->left : $g->top;
            $size = $horizontal ? $g->width : $g->height;
            if ($position - $start !== $used || $size > $extent - $used) {
                throw new UnexpectedValueException('Layout child position or extent disagrees with its parent.');
            }
            $used += $size;
        }
        if ($used !== $extent) {
            throw new UnexpectedValueException('Layout children do not fill their parent.');
        }

        return new LayoutCell($horizontal ? 'horizontal' : 'vertical', $geometry, null, $children);
    }

    private function modernCell(mixed $cell): LayoutCell
    {
        if (!$cell instanceof stdClass || !isset($cell->t, $cell->w, $cell->h, $cell->x, $cell->y)
            || !is_int($cell->w) || !is_int($cell->h) || !is_int($cell->x) || !is_int($cell->y)) {
            throw new UnexpectedValueException('Invalid version 2 layout geometry.');
        }
        $geometry = new Geometry($cell->w, $cell->h, $cell->x, $cell->y);
        if ($cell->t === 'p') {
            $z = $cell->z ?? null;
            if (!isset($cell->I, $cell->i) || !is_string($cell->I) || !is_int($cell->i) || $cell->i < 0
                || $z !== null && (!is_int($z) || $z < 0)
                || $z === null && property_exists($cell, 'z')
                || property_exists($cell, 'a') && !is_bool($cell->a)
                || property_exists($cell, 'l') && (!is_int($cell->l) || $cell->l < 0)
                || property_exists($cell, 'c')) {
                throw new UnexpectedValueException('Invalid version 2 pane leaf.');
            }

            return new LayoutCell('pane', $geometry, $this->paneId($cell->I), z: $z);
        }
        if (!in_array($cell->t, ['h', 'v'], true) || !isset($cell->c) || !is_array($cell->c) || !array_is_list($cell->c) || $cell->c === []) {
            throw new UnexpectedValueException('Invalid version 2 layout branch.');
        }

        return new LayoutCell($cell->t === 'h' ? 'horizontal' : 'vertical', $geometry, null, array_map($this->modernCell(...), $cell->c));
    }

    private function paneId(string $value): PaneId
    {
        if (isset($this->panes[$value])) {
            throw new UnexpectedValueException("Duplicate pane $value in layout.");
        }
        $this->panes[$value] = true;

        return new PaneId($value);
    }
}
