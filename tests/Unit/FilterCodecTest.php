<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use InvalidArgumentException;
use LibTmux\Exception\UnrepresentableFilter;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneId;
use LibTmux\Query\FilterCodec;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\WireProfile;
use LibTmux\Tests\Support\GraphFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class FilterCodecTest extends TestCase
{
    public function testProfilesAndNativeScalarTypes(): void
    {
        $active = PaneFields::active()->eq(true);
        $rust = '{"version":1,"target":"pane","expr":{"op":"eq","field":"pane_active","value":true}}';
        $ts = '{"version":1,"model":"pane","where":{"pane_active":"1"}}';
        self::assertSame($rust, FilterCodec::encode($active));
        self::assertSame($ts, FilterCodec::encode($active, WireProfile::TypeScriptV1));
        self::assertSame($ts, FilterCodec::encode(FilterCodec::decode(Pane::class, $ts, WireProfile::TypeScriptV1), WireProfile::TypeScriptV1));
        $width = PaneFields::width()->gte(65);
        $expr = FilterCodec::toArray($width)['expr'];
        self::assertIsArray($expr);
        self::assertSame('65', $expr['value']);
        self::assertSame(['op' => 'and', 'args' => [
            ['op' => 'gte', 'field' => 'pane_width', 'value' => '2'],
            ['op' => 'lte', 'field' => 'pane_width', 'value' => '4'],
        ]], FilterCodec::toArray(PaneFields::width()->between(2, 4))['expr']);
        $this->expectException(UnrepresentableFilter::class);
        FilterCodec::encode($width, WireProfile::TypeScriptV1);
    }

    public function testEveryAdvertisedOperatorRoundTripsInBothPhpForms(): void
    {
        $text = PaneFields::title();
        $number = PaneFields::width();
        $id = PaneFields::id()->eq(new PaneId('%1'));
        $panes = GraphFixture::snapshot()->panes();
        foreach ([
            $text->eq('01'), $text->in('01', '02'),
            $number->gt(60), $number->gte(70), $number->lt(70), $number->lte(60), $number->between(60, 65), $number->in(60, 90),
            PaneFields::active()->in(false, true), $id, $id->or($text->eq('x')), $id->and($number->gt(50)), $id->not(),
        ] as $filter) {
            $json = FilterCodec::encode($filter);
            $array = FilterCodec::toArray($filter);
            $expected = $panes->matching($filter)->toArray();
            foreach ([$array, $json] as $document) {
                $decoded = FilterCodec::decode(Pane::class, $document);
                self::assertSame($array, FilterCodec::toArray($decoded));
                self::assertSame($expected, $panes->matching($decoded)->toArray());
            }
        }
    }

    /** @return list<array{string}> */
    public static function malformed(): array
    {
        return [
            ['{"version":1,"target":"pane","expr":{"field":"pane_width","op":"eq","value":65}}'],
            ['{"version":1,"target":"pane","expr":{"field":"pane_width","op":"gte","value":"01"}}'],
            ['{"version":1,"target":"session","expr":{}}'],
            ['{"version":1,"target":"pane","expr":{"field":"pane_active","op":"eq","value":"1"}}'],
            ['{"version":1,"target":"pane","expr":{"field":"absent","op":"eq","value":"x"}}'],
            ['{"version":1,"target":"pane","expr":{"op":"and","args":{}}}'],
            ['{"version":1,"target":"pane","expr":{"op":"and","args":[],"ignored":0}}'],
            ['{"version":1,"model":"pane","where":{"pane_active":"1"}}'],
        ];
    }

    #[DataProvider('malformed')]
    public function testCheckedStructureAndTypes(string $document): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('$');
        FilterCodec::decode(Pane::class, $document);
    }

    public function testLocalPcreAndInvalidUtf8AreNotExported(): void
    {
        foreach ([PaneFields::title()->matches(new PcrePattern('/a/')), PaneFields::title()->eq("\xff"), PaneFields::width()->eq(PHP_INT_MAX),
            PaneFields::title()->contains('caf'), PaneFields::title()->startsWith('caf'), PaneFields::title()->endsWith('brown'),
        ] as $filter) {
            try {
                FilterCodec::encode($filter);
                self::fail('Unrepresentable filter exported.');
            } catch (UnrepresentableFilter $e) {
                self::assertStringContainsString('$.expr', $e->getMessage());
            }
        }
        $this->expectException(UnexpectedValueException::class);
        FilterCodec::decode(Pane::class, '{"version":1,"target":"pane","expr":{},"expr":{}}');
    }

    public function testArrayBudgetStopsRecursion(): void
    {
        $node = ['op' => 'eq', 'field' => 'pane_active', 'value' => true];
        for ($i = 0; $i < 26; ++$i) {
            $node = ['op' => 'not', 'expr' => $node];
        }
        $this->expectException(InvalidArgumentException::class);
        FilterCodec::decode(Pane::class, ['version' => 1, 'target' => 'pane', 'expr' => $node]);
    }

    public function testArraySizeIncludesJsonEscapes(): void
    {
        $node = ['op' => 'eq', 'field' => 'pane_title', 'value' => str_repeat("\x01", 45000)];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('byte limit');
        FilterCodec::decode(Pane::class, ['version' => 1, 'target' => 'pane', 'expr' => $node]);
    }

    public function testFieldsSeparateLocalMethodsFromEachWireProfile(): void
    {
        $rows = file(dirname(__DIR__, 2) . '/docs/fields.md', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($rows);
        $supported = [0, 0];
        foreach ($rows as $row) {
            if (!str_contains($row, '<a id="field-')) {
                continue;
            }
            $cells = array_map(trim(...), explode('|', trim($row, '|')));
            self::assertCount(7, $cells, $row);
            [, , , , $local, $rust, $ts] = $cells;
            if (str_contains($row, 'id="field-pane-title"')) {
                foreach (['startsWith()', 'matches()'] as $method) {
                    self::assertStringContainsString($method, $local);
                    self::assertStringNotContainsString($method, $rust);
                    self::assertStringNotContainsString($method, $ts);
                }
            }
            if (str_contains($row, 'id="field-pane-width"')) {
                self::assertStringContainsString('between()', $rust);
            }
            if (str_contains($row, 'id="field-pane-active"')) {
                self::assertSame('`eq()`', $ts);
            }
            $supported[0] += (int) ($rust !== '—');
            $supported[1] += (int) ($ts !== '—');
        }
        self::assertSame([20, 1], $supported);
        $descriptors = array_sum(array_map(count(...), Catalogue::FIELDS))
            + array_sum(array_map(count(...), Catalogue::DERIVED))
            + array_sum(array_map(count(...), Catalogue::RELATIONS));
        self::assertCount($descriptors, array_filter($rows, static fn(string $row): bool => str_contains($row, '<a id="field-')));
    }
}
