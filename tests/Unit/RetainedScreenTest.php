<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\ProgramStatusUnavailable;
use LibTmux\ProgramResult;
use LibTmux\Transport\PaneStatus;
use LibTmux\Transport\RetainedScreen;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RetainedScreenTest extends TestCase
{
    /** @param int<1, max> $chunk */
    #[TestWith([1])]
    #[TestWith([7])]
    #[TestWith([4096])]
    public function testOneReplyGivesTheHistoryAndTheScreen(int $chunk): void
    {
        // The wrapped line starts in the history and ends on the screen. The last row wraps into nothing.
        $rows = "-3 -  \n-2 - first\n-1 W aaaa\n0 - bb\n1 X 7 - text\n2 W cccc\n";
        $screen = new RetainedScreen('mark');
        foreach (str_split("1|7||3|2000|||4|3|0|0|2|||.\nmark\na hook printed this\n" . $rows, $chunk) as $part) {
            $screen->receive($part);
        }
        $status = PaneStatus::parse($screen->status());
        self::assertNotNull($status);
        self::assertTrue($screen->holds($status));
        self::assertTrue($screen->marked($status));
        $result = $screen->result($status, null, true, false);
        self::assertSame(['first', 'aaaa'], $result->history);
        self::assertSame("bb\n7 - text\ncccc", $result->visibleScreen);
        self::assertSame(['first', 'aaaabb', '7 - text'], $result->completeLines());
        self::assertFalse($result->lastLineComplete);
    }

    #[TestWith(["0 - a\n"])]
    #[TestWith(["-1 - a\n0 - b\n"])]
    #[TestWith(["-1 - a\n1 - c\n"])]
    #[TestWith([''])]
    public function testAReplyWithoutEveryRowIsNotWhole(string $rows): void
    {
        $status = '1|7||1|2000|0|0|4|2|0|0|1|||.';
        $screen = new RetainedScreen(null);
        $screen->receive("$status\n$rows");
        $parsed = PaneStatus::parse($status);
        self::assertNotNull($parsed);
        self::assertFalse($screen->holds($parsed));
        $screen->receive("-1 - a\n0 - b\n1 - c\n");
        self::assertInstanceOf(ProgramResult::class, $screen->result($parsed, null, true, false));
    }

    /** @param int<1, max> $chunk */
    #[TestWith([1_048_576, true])]
    #[TestWith([1000, true])]
    #[TestWith([1000, false])]
    public function testOnlyWholeRowsAreKeptBeyondTheByteLimit(int $chunk, bool $atLine): void
    {
        // The limit falls into the third row, or right behind it.
        $last = str_repeat('c', 600_000);
        $fourth = str_repeat('d', 1_048_576 - 600_000 - ($atLine ? 2 : 3));
        $screen = new RetainedScreen('mark');
        $reply = "1|7||3|2000|||700000|2|0|0|1|||.\nmark\n-3 -  \n-2 - " . str_repeat('a', 400_000) . "\n-1 - bbbb\n0 - $fourth\n1 - $last\n";
        foreach (str_split($reply, $chunk) as $part) {
            $screen->receive($part);
        }
        $status = PaneStatus::parse($screen->status());
        self::assertNotNull($status);
        $result = $screen->result($status, null, true, false);
        self::assertTrue($result->clipped);
        self::assertSame([], $result->history);
        self::assertTrue($result->completeLines() === [$fourth, $last]);
    }

    public function testAStatusRowIsWholeOnlyWithItsLastMark(): void
    {
        self::assertNull(PaneStatus::parse(''));
        self::assertNull(PaneStatus::parse('1|7||3|2000|0|0|80|24|0|0|2|'));
        self::assertTrue(PaneStatus::parse('0||TERM|3|2000|0|0|80|24|0|0|2|||.')?->ended());
        self::assertFalse(PaneStatus::parse('0|||3|2000|0|0|80|24|0|0|2|42|0|.')?->ended());
        $this->expectException(ProgramStatusUnavailable::class);
        PaneStatus::parse('1|256||3|2000|0|0|80|24|0|0|2|||.');
    }
}
