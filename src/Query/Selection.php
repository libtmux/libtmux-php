<?php

declare(strict_types=1);

namespace LibTmux\Query;

use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use LibTmux\Exception\MultipleMatchesException;
use LibTmux\Exception\NoMatchException;
use LibTmux\Model\Id;
use Traversable;
use UnexpectedValueException;

/**
 * A typed list of snapshot objects, in the order they were observed. Narrow it, then read one object or all of them.
 *
 * @template T of object
 * @implements IteratorAggregate<int, T>
 */
final readonly class Selection implements IteratorAggregate, Countable
{
    /** @var list<T> */
    private array $items;

    /**
     * Keep the items in their order. An item of another class throws `InvalidArgumentException`.
     *
     * @param class-string<T> $model The class or interface of the selected objects.
     * @param iterable<T> $items
     */
    public function __construct(public string $model, iterable $items)
    {
        if (!class_exists($model) && !interface_exists($model)) {
            throw new InvalidArgumentException("Unknown selection model $model.");
        }
        $rows = [];
        foreach ($items as $item) {
            if (!$item instanceof $model) {
                throw new InvalidArgumentException("Expected selection element of type $model.");
            }
            $rows[] = $item;
        }
        $this->items = $rows;
    }

    /**
     * Iterate over the selected objects in their observed order.
     *
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        yield from $this->items;
    }

    /**
     * Keep the rows for which the predicate returns true, in their observed order.
     *
     * @param callable(T): bool $predicate Return true to keep the object. Any result that is not a bool throws
     *     `UnexpectedValueException`.
     * @return self<T>
     */
    public function filter(callable $predicate): self
    {
        $matches = [];
        foreach ($this->items as $item) {
            if (self::predicateResult($predicate($item))) {
                $matches[] = $item;
            }
        }

        return new self($this->model, $matches);
    }

    private static function predicateResult(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new UnexpectedValueException('A selection predicate must return bool.');
        }

        return $value;
    }

    /**
     * Apply a saved or local field filter to observations of its declared model.
     *
     * @param Filter<T> $filter The condition that each object must meet.
     * @return self<T>
     * @example ../../examples/filter-exchange.php
     */
    public function matching(Filter $filter): self
    {
        if ($filter->model !== $this->model) {
            throw new InvalidArgumentException("Cannot apply a $filter->model filter to $this->model.");
        }

        return $this->filter($filter->matches(...));
    }

    /**
     * Return the first observed row, or null for an empty selection.
     *
     * @return T|null
     */
    public function first(): ?object
    {
        return $this->items[0] ?? null;
    }

    /**
     * Return the only matching row.
     *
     * @return T
     * @throws NoMatchException The selection is empty. Use {@link self::oneOrNull()} when absence is expected.
     * @throws MultipleMatchesException Several rows matched. Narrow the selection with {@link self::matching()} or inspect {@link self::toArray()}.
     * @example ../../examples/select-pane.php
     */
    public function one(): object
    {
        return $this->oneOrNull() ?? throw new NoMatchException("No $this->model matched.");
    }

    /**
     * Return the only row, or null for an empty selection.
     *
     * @return T|null
     * @throws MultipleMatchesException Several rows matched. Refine the predicate or iterate over the selection.
     */
    public function oneOrNull(): ?object
    {
        if (isset($this->items[1])) {
            $ids = [];
            foreach (array_slice($this->items, 0, 5) as $item) {
                $id = get_object_vars($item)['id'] ?? null;
                if ($id instanceof Id) {
                    $ids[] = $id->value;
                }
            }
            $sample = $ids === [] ? '' : ' (' . implode(', ', $ids) . ')';
            throw new MultipleMatchesException(sprintf('Expected one %s, found %d%s.', $this->model, $this->count(), $sample));
        }

        return $this->first();
    }

    /** Return whether the selection holds at least one object. */
    public function exists(): bool
    {
        return $this->items !== [];
    }

    /** Return the number of selected objects. */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Return the selected objects in their observed order.
     *
     * @return list<T>
     */
    public function toArray(): array
    {
        return $this->items;
    }

    /**
     * Transform the selected rows in their observed order.
     *
     * @template U
     * @param callable(T): U $transform Returns the new value for one object.
     * @return list<U>
     */
    public function map(callable $transform): array
    {
        return array_map($transform, $this->items);
    }
}
