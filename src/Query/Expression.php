<?php

declare(strict_types=1);

namespace LibTmux\Query;

use InvalidArgumentException;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Client;
use LibTmux\Model\Observation;
use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\Model\Window;
use LibTmux\Model\WindowLink;

/** @internal */
final readonly class Expression
{
    /**
     * @param class-string<Observation> $model
     * @param list<string|int|bool> $values
     * @param list<self> $children
     */
    private function __construct(
        public string $model,
        public string $op,
        public string $field = '',
        public array $values = [],
        public array $children = [],
        public ?PcrePattern $pattern = null,
    ) {}

    /**
     * @param class-string<Observation> $model
     * @param list<int|string|bool> $values
     */
    public static function scalar(string $model, string $field, string $op, array $values, ?PcrePattern $pattern = null): self
    {
        $type = $model === Pane::class && $field === 'placement_kind' ? 'placement' : (Catalogue::fields($model)[$field][1] ?? '');
        if (!in_array($op, Catalogue::operators($type), true)) {
            throw new InvalidArgumentException("Cannot apply $op to $field on $model.");
        }
        $count = count($values);
        if (($op === 'in' ? false : $count !== (in_array($op, ['is_null', 'pcre'], true) ? 0 : 1))
            || ($op === 'pcre') !== ($pattern !== null)) {
            throw new InvalidArgumentException("Invalid operand count for $op.");
        }
        foreach ($values as $value) {
            $valid = match ($type) {
                'uint', 'nullable-uint', 'int' => is_int($value),
                'bool' => is_bool($value),
                'placement' => $value === 'tiled' || $value === 'floating',
                default => is_string($value),
            };
            if (!$valid) {
                throw new InvalidArgumentException("Invalid $type operand for $field.");
            }
            if (is_string($value) && str_ends_with($type, '-id')) {
                if ($value === '') {
                    throw new InvalidArgumentException("Expected a canonical ID for $field.");
                }
                Catalogue::convert($type, $value);
            }
        }

        return new self($model, $op, $field, $values, pattern: $pattern);
    }

    /**
     * @param class-string<Observation> $model
     * @param list<self> $children
     */
    public static function group(string $model, string $op, array $children): self
    {
        if (!in_array($op, ['and', 'or', 'not'], true) || $op === 'not' && count($children) !== 1) {
            throw new InvalidArgumentException('Invalid filter grouping.');
        }
        foreach ($children as $child) {
            if ($model !== $child->model) {
                throw new InvalidArgumentException("Filter model $child->model cannot be composed with $model.");
            }
        }

        return new self($model, $op, children: $children);
    }

    /** @param class-string<Observation> $model */
    public static function relation(string $model, string $field, string $op, self $child): self
    {
        $relation = Catalogue::RELATIONS[$model][$field] ?? null;
        if ($relation === null || $relation[1] !== $child->model
            || !in_array($op, $relation[0] === 'many' ? ['any', 'all', 'none'] : ['is', 'is_not'], true)) {
            throw new InvalidArgumentException("Invalid $op relation at $model.$field.");
        }

        return new self($model, $op, $field, children: [$child]);
    }

    public function matches(Observation $row): bool
    {
        if ($row::class !== $this->model) {
            throw new InvalidArgumentException('Filter and observation models differ.');
        }
        if ($this->op === 'not') {
            return !$this->children[0]->matches($row);
        }
        if ($this->op === 'and' || $this->op === 'or') {
            $and = $this->op === 'and';
            foreach ($this->children as $child) {
                if ($child->matches($row) !== $and) {
                    return !$and;
                }
            }

            return $and;
        }
        if ($this->children !== []) {
            return $this->matchRelation($row);
        }
        $value = $this->field === 'placement_kind' && $row instanceof Pane ? $row->placementKind()->value : $row->value($this->field);
        if ($this->op === 'is_null' || $value === null) {
            return $this->op === 'is_null' && $value === null;
        }
        $operand = $this->values[0] ?? null;

        return match ($this->op) {
            'eq' => $value === $operand,
            'in' => in_array($value, $this->values, true),
            'gt' => $value > $operand,
            'gte' => $value >= $operand,
            'lt' => $value < $operand,
            'lte' => $value <= $operand,
            'contains' => is_string($value) && is_string($operand) && str_contains($value, $operand),
            'starts_with' => is_string($value) && is_string($operand) && str_starts_with($value, $operand),
            'ends_with' => is_string($value) && is_string($operand) && str_ends_with($value, $operand),
            'pcre' => is_string($value) && $this->pattern !== null && $this->pattern->matches($value),
            default => throw new InvalidArgumentException("Unknown filter operation $this->op."),
        };
    }

    private function matchRelation(Observation $row): bool
    {
        $related = match (true) {
            $row instanceof Pane => $row->window(),
            $row instanceof Client => $row->session(),
            $row instanceof Session => $row->windowLinks(),
            $row instanceof Window => $row->panes(),
            $row instanceof WindowLink && $this->field === 'window' => $row->window(),
            $row instanceof WindowLink => $row->session(),
            default => throw new InvalidArgumentException('Unknown relation owner.'),
        };
        $predicate = $this->children[0];
        if (!$related instanceof Selection) {
            $matches = $related !== null && $predicate->matches($related);

            return $this->op === 'is' ? $matches : !$matches;
        }
        foreach ($related as $child) {
            $matches = $predicate->matches($child);
            if ($this->op === 'all' && !$matches || $this->op === 'none' && $matches) {
                return false;
            }
            if ($this->op === 'any' && $matches) {
                return true;
            }
        }

        return $this->op !== 'any';
    }
}
