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
 * @template T of object
 * @implements IteratorAggregate<int, T>
 */
final readonly class Selection implements IteratorAggregate, Countable
{
    /** @var list<T> */
    private array $items;

    /**
     * @param class-string<T> $model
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

    /** @return Traversable<int, T> */
    public function getIterator(): Traversable
    {
        yield from $this->items;
    }

    /**
     * @param callable(T): bool $predicate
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
     * @param Filter<T> $filter
     * @return self<T>
     */
    public function matching(Filter $filter): self
    {
        if ($filter->model !== $this->model) {
            throw new InvalidArgumentException("Cannot apply a $filter->model filter to $this->model.");
        }

        return $this->filter($filter->matches(...));
    }

    /** @return T|null */
    public function first(): ?object
    {
        return $this->items[0] ?? null;
    }

    /** @return T */
    public function one(): object
    {
        return $this->oneOrNull() ?? throw new NoMatchException("No $this->model matched.");
    }

    /** @return T|null */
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

    public function exists(): bool
    {
        return $this->items !== [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return list<T> */
    public function toArray(): array
    {
        return $this->items;
    }

    /**
     * @template U
     * @param callable(T): U $transform
     * @return list<U>
     */
    public function map(callable $transform): array
    {
        return array_map($transform, $this->items);
    }
}
