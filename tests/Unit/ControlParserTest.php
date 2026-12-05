<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\OutputLost;
use LibTmux\Model\SessionId;
use LibTmux\OutputChunk;
use LibTmux\Transport\ControlParser;
use PHPUnit\Framework\TestCase;

final class ControlParserTest extends TestCase
{
    private const string START = "%begin 100 8 0\n%end 100 8 0\n%session-changed \$12 work\n";

    public function testFragmentedBinaryAndFutureExtendedHeadersKeepTheirPane(): void
    {
        $parser = new ControlParser(new SessionId('$12'));
        $got = [];
        $stream = self::START . "%client-session-changed client-91 \$0 other\n"
            . "%output %1 a\\000\\134\\377\n%extended-output %22 45 new:field more : x : y\\015\\012\n";
        foreach (str_split($stream) as $byte) {
            $parser->push($byte, static function (OutputChunk $chunk, int $sequence) use (&$got): void {
                $got[] = [$chunk->paneId->value, $chunk->bytes, $sequence];
            });
        }
        self::assertTrue($parser->attached());
        self::assertSame([['%1', "a\0\\\xff", 5], ['%22', "x : y\r\n", 6]], $got);
        self::assertSame(0, $parser->bufferedBytes());
    }

    public function testAReaderJoiningMidRecordStartsAfterThatRecord(): void
    {
        $parser = new ControlParser(new SessionId('$12'));
        $numbers = [];
        $collect = static function (OutputChunk $chunk, int $number) use (&$numbers): void {
            $numbers[] = $number;
        };
        $parser->push(self::START . '%output %1 old\\0', $collect);
        $cutoff = $parser->boundary();
        $parser->push("12\n%output %1 fresh\n", $collect);
        self::assertSame([4, 5], $numbers);
        self::assertSame(4, $cutoff);
    }

    public function testDiscardEndsTheEpochEvenWhenItsRemainingBytesResembleARecord(): void
    {
        $parser = new ControlParser(new SessionId('$12'));
        $reject = static fn() => self::fail('The discarded record suffix was published as pane data.');
        $parser->push(self::START . '%output %2 old-', $reject);
        $parser->discard();
        self::assertSame(0, $parser->bufferedBytes());
        $this->expectException(OutputLost::class);
        $parser->push("%output %3 forged\n", $reject);
    }

    public function testContinueCannotReviveALostEpoch(): void
    {
        $parser = new ControlParser(new SessionId('$12'));
        $ignore = static fn() => self::fail('Output escaped a paused epoch.');
        try {
            $parser->push(self::START . "%pause %1\n", $ignore);
            self::fail('A paused observer remained readable.');
        } catch (OutputLost $original) {
            self::assertSame('paused', $original->reason);
        }
        try {
            $parser->push("%continue %1\n%output %1 later\n", $ignore);
            self::fail('A later continue revived the old epoch.');
        } catch (OutputLost $later) {
            self::assertSame($original, $later);
        }
    }

    public function testAmbiguousBlocksLossAndBadEscapesEndDelivery(): void
    {
        $cases = [
            ["%begin 10 1 0\n%end 10 2 0\n", 'protocol'],
            ["%begin 10 1 0\n%output %1 injected\n", 'protocol'],
            ["%begin 10 1 0\n%pause %0\n", 'protocol'],
            [self::START . "%session-changed \$1 elsewhere\n", 'session-changed'],
            [self::START . "%exit lost server\n", 'disconnected'],
            [self::START . "%message maintenance\n", 'protocol'],
            [self::START . "%config-error missing file\n", 'protocol'],
            [self::START . "%subscription-changed status\n", 'protocol'],
            [self::START . "%output %1 bad\\40\n", 'protocol'],
            [self::START . "%output %1 bad\\777\n", 'protocol'],
            [self::START . "%extended-output %1 10 header without delimiter\n", 'protocol'],
            [self::START . "%other-event %1\n", 'protocol'],
            [self::START . str_repeat('x', 1_048_577), 'overflow'],
        ];
        foreach ($cases as [$wire, $reason]) {
            $parser = new ControlParser(new SessionId('$12'));
            try {
                $parser->push($wire, static fn() => self::fail('Unexpected pane data.'));
                self::fail('Expected terminal loss.');
            } catch (OutputLost $failure) {
                self::assertSame($reason, $failure->reason);
            }
        }
    }
}
