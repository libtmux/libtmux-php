<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use InvalidArgumentException;
use LibTmux\Format\Catalogue;
use LibTmux\Format\CheckedJson;
use LibTmux\Format\Records;
use LibTmux\Model\Layout;
use LibTmux\Model\Pane;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class FormatTest extends TestCase
{
    public function testEveryByteAcrossChunkBoundaries(): void
    {
        $bytes = implode('', array_map(chr(...), range(1, 255))) . '\\n';
        $records = new Records(2);
        $wire = '"' . addcslashes($bytes, '"\\') . '"' . "\t\"\"\n";
        foreach (str_split($wire) as $byte) {
            $records->feed($byte);
        }
        self::assertSame([[$bytes, '']], $records->finish());
        self::assertSame([], (new Records(1))->finish());
    }

    /** @return list<array{string, int, int, int, int}> */
    public static function malformed(): array
    {
        return [
            ['"', 20, 20, 20, 2], ['"\\', 20, 20, 20, 2], ["\"a\"\t", 20, 20, 20, 2],
            ["\"a\"\n", 20, 20, 20, 2], ["\"a\"\t\"b\"\t", 20, 20, 20, 2],
            ["\"ab\"\t\"b\"\n", 1, 20, 20, 2], ["\"a\"\t\"b\"\n", 9, 3, 20, 2],
            ["\"a\"\t\"b\"\n", 9, 20, 3, 2], [str_repeat("\"a\"\t\"b\"\n", 2), 9, 20, 80, 1],
        ];
    }

    #[DataProvider('malformed')]
    public function testBadFramingReportsPosition(string $wire, int $field, int $row, int $bytes, int $rows): void
    {
        $decoder = new Records(2, $field, $row, $bytes, $rows);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/row [12], column [12], byte [0-9]+/');
        $decoder->feed($wire);
        $decoder->finish();
    }

    /** @return list<array{string,string}> */
    public static function invalidScalars(): array
    {
        return [['uint', '01'], ['uint', '-1'], ['int', (string) PHP_INT_MAX . '1'], ['bool', 'true'], ['pane-id', '@1'], ['pane-id', '%09']];
    }

    #[DataProvider('invalidScalars')]
    public function testRejectsMalformedScalar(string $type, string $bytes): void
    {
        $this->expectException(in_array($type, ['pane-id'], true) ? InvalidArgumentException::class : UnexpectedValueException::class);
        Catalogue::convert($type, $bytes);
    }

    public function testProjectionsAndKnownAbsence(): void
    {
        self::assertContains('pane_z', Catalogue::projection([Pane::class], '3.8'));
        self::assertContains('pane_z', Catalogue::projection([Pane::class], '3.8a'));
        self::assertNotContains('pane_z', Catalogue::projection([Pane::class], '3.3a'));
        self::assertNull(Catalogue::convert('nullable-uint', ''));
        self::assertSame('', Catalogue::convert('text', ''));
        self::assertFalse(Catalogue::convert('bool', '0'));
    }

    public function testLayoutReadsBothFormats(): void
    {
        $tree = '80x24,0,0{39x24,0,0,1,40x24,40,0,2}';
        $sum = 0;
        foreach (str_split($tree) as $byte) {
            $sum = ((($sum >> 1) | (($sum & 1) << 15)) + ord($byte)) & 65535;
        }
        $raw = sprintf('%04x,%s', $sum, $tree);
        $legacy = Layout::parse($raw);
        self::assertSame($raw, $legacy->raw);
        self::assertSame('%2', $legacy->root->children[1]->paneId?->value);
        $v2 = '{"V":2,"L":{"t":"p","w":9,"h":4,"x":-2,"y":3,"z":1,"i":2,"I":"%8"}}';
        $modern = Layout::parse($v2, modern: true);
        self::assertSame(-2, $modern->root->geometry->left);
        self::assertSame(1, $modern->root->z);
        $this->expectException(UnexpectedValueException::class);
        Layout::parse('ffff,' . $tree);
    }

    public function testRejectsDuplicateEncodedProperty(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('duplicate JSON property');
        CheckedJson::decode('{"expr":{"op":1,"\u006f\u0070":2}}');
    }
}
