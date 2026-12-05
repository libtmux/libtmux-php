<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use InvalidArgumentException;
use LibTmux\Exception\UnrepresentableFilter;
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
}
