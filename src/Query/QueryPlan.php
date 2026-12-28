<?php

declare(strict_types=1);

namespace LibTmux\Query;

use LibTmux\Format\Catalogue;
use LibTmux\Model\Pane;

/** How a pane query will run: the condition tmux evaluates, and the condition left for PHP. */
final readonly class QueryPlan
{
    /**
     * @param list<string> $relationLoads
     * @param list<string> $reasons
     * @param list<string> $projection
     */
    private function __construct(
        public Pushdown $policy,
        public ?string $nativePredicate,
        public ?Expression $nativeExpression,
        public ?Expression $localRemainder,
        public bool $eligible,
        public array $relationLoads,
        public array $reasons,
        public array $projection,
        public string $target = Pane::class,
        public string $identity = 'physical pane ID in first-observed order',
        public string $assumption = 'tmux 3.3a or later with checked pane fields',
    ) {}

    /** @param Filter<Pane>|null $filter */
    public static function forPanes(?Filter $filter, Pushdown $policy): self
    {
        $expr = $filter?->expression;
        $native = $nativeExpression = $remainder = null;
        $reasons = [];
        if ($expr !== null && $policy !== Pushdown::Never) {
            $native = self::compile($expr);
            if ($native !== null) {
                $nativeExpression = $expr;
            } elseif ($expr->op === 'and') {
                $leading = [];
                foreach ($expr->children as $child) {
                    $candidate = Expression::group(Pane::class, 'and', [...$leading, $child]);
                    $compiled = self::compile($candidate);
                    if ($compiled === null) {
                        break;
                    }
                    $leading[] = $child;
                    $nativeExpression = $candidate;
                    $native = $compiled;
                }
                $remainder = Expression::group(Pane::class, 'and', array_slice($expr->children, count($leading)));
            } else {
                $remainder = $expr;
            }
        } else {
            $remainder = $expr;
        }
        if ($remainder !== null) {
            $reasons[] = $policy === Pushdown::Never ? 'Local evaluation requested.' : 'The remaining operators need local evaluation to preserve their values and errors.';
        }

        return new self($policy, $native, $nativeExpression, $remainder, $remainder === null, self::relations($expr), $reasons, array_keys(Catalogue::fields(Pane::class)));
    }

    private static function compile(Expression $expr): ?string
    {
        // Groups add nested FORMAT expansions. Reserve room for the outer daemon guard and tmux's encoded command.
        $remaining = 24;

        return self::compileNode($expr, $remaining);
    }

    private static function compileNode(Expression $expr, int &$remaining): ?string
    {
        if ($expr->model !== Pane::class || --$remaining < 0) {
            return null;
        }
        if ($expr->op === 'and' || $expr->op === 'or') {
            $and = $expr->op === 'and';
            $result = $and ? '1' : '0';
            foreach ($expr->children as $child) {
                $term = self::compileNode($child, $remaining);
                if ($term === null) {
                    return null;
                }
                $result = '#{' . ($and ? '&&' : '||') . ':' . $result . ',' . $term . '}';
            }

            return $result;
        }
        if ($expr->op === 'not') {
            $term = self::compileNode($expr->children[0], $remaining);

            return $term === null ? null : '#{==:' . $term . ',0}';
        }
        $value = $expr->values[0] ?? null;
        if (in_array($expr->field, ['pane_active', 'pane_dead'], true) && $expr->op === 'eq' && is_bool($value)) {
            return '#{==:#{' . $expr->field . '},' . ($value ? '1' : '0') . '}';
        }
        if (!in_array($expr->field, ['pane_width', 'pane_height'], true)
            || !is_int($value) || $value < -9007199254740991 || $value > 9007199254740991) {
            return null;
        }
        $comparison = ['gte' => '>=', 'gt' => '>', 'lte' => '<=', 'lt' => '<', 'eq' => '=='][$expr->op] ?? null;

        return $comparison === null ? null : '#{e|' . $comparison . '|:#{' . $expr->field . '},' . $value . '}';
    }

    /** @return list<string> */
    private static function relations(?Expression $expr): array
    {
        if ($expr === null) {
            return [];
        }
        $loads = [];
        if (in_array($expr->op, ['any', 'all', 'none', 'is', 'is_not'], true)) {
            $loads[] = $expr->model . '::' . $expr->field;
        }
        foreach ($expr->children as $child) {
            array_push($loads, ...self::relations($child));
        }

        return array_values(array_unique($loads));
    }
}
