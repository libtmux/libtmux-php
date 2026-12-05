<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use InvalidArgumentException;
use LibTmux\Exception\MultipleMatchesException;
use LibTmux\Exception\NoMatchException;
use LibTmux\Query\Selection;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

final class SelectionTest extends TestCase
{
    public function testEagerDenseReplayWithNativeCallables(): void
    {
        $first = new stdClass();
        $second = new stdClass();
        $rows = new Selection(stdClass::class, [2 => $first, 9 => $second, 15 => $first]);
        $policy = new class ($first) {
            public int $calls = 0;

            public function __construct(private readonly stdClass $wanted) {}

            public function __invoke(stdClass $row): bool
            {
                ++$this->calls;

                return $row === $this->wanted;
            }
        };
        $matches = $rows->filter($policy);
        self::assertSame(3, $policy->calls);
        self::assertSame([$first, $first], iterator_to_array($matches));
        self::assertSame([$first, $first], $rows->filter($policy->__invoke(...))->toArray());
        self::assertSame([$first], $rows->filter(static fn(stdClass $row): bool => $row === $second)->map(static fn(): stdClass => $first));
        self::assertCount(2, $matches);
        self::assertTrue($matches->exists());
        self::assertSame($first, $matches->first());
        $pairs = [];
        foreach ($matches as $a) {
            foreach ($matches as $b) {
                $pairs[] = [$a, $b];
            }
        }
        self::assertCount(4, $pairs);
        self::assertSame(6, $policy->calls);
        $this->expectException(MultipleMatchesException::class);
        $matches->oneOrNull();
    }

    public function testEmptyRetainsModelAndHasDistinctCardinality(): void
    {
        $empty = new Selection(stdClass::class, []);
        self::assertSame(stdClass::class, $empty->model);
        self::assertFalse($empty->exists());
        self::assertNull($empty->first());
        self::assertNull($empty->oneOrNull());
        $row = new stdClass();
        self::assertSame($row, (new Selection(stdClass::class, [$row]))->one());
        $this->expectException(NoMatchException::class);
        $empty->one();
    }

    public function testNonBooleanPredicateFails(): void
    {
        $rows = new Selection(stdClass::class, [new stdClass()]);
        $this->expectException(UnexpectedValueException::class);
        // @phpstan-ignore argument.type (exercise an unchecked PHP caller)
        $rows->filter(static fn(): int => 1);
    }

    public function testMismatchedElementFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Selection(stdClass::class, [new \ArrayObject()]);
    }

    public function testEmptyRejectsUnknownModel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        // @phpstan-ignore argument.type (exercise an unchecked model string)
        new Selection('MissingObservation', []);
    }
}
