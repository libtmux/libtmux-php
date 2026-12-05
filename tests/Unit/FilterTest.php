<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use InvalidArgumentException;
use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Exception\UnloadedField;
use LibTmux\Exception\UnsupportedField;
use LibTmux\Model\Client;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneId;
use LibTmux\Model\PlacementKind;
use LibTmux\Query\ClientFields;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\Selection;
use LibTmux\Query\SessionFields;
use LibTmux\Query\WindowFields;
use LibTmux\Query\WindowLinkFields;
use LibTmux\Snapshot;
use LibTmux\Tests\Support\GraphFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FilterTest extends TestCase
{
    public function testGroupedChildrenAndIndependentQuantifiers(): void
    {
        $snapshot = GraphFixture::snapshot();
        $editor = PaneFields::currentCommand()->in(...['vim', 'nvim']);
        $wide = PaneFields::width()->gte(65);
        $some = WindowFields::panes();
        self::assertFalse($snapshot->windows()->matching($some->any($editor->and($wide)))->exists());
        self::assertTrue($snapshot->windows()->matching($some->any($editor)->and($some->any($wide)))->exists());
        $throughLink = SessionFields::windowLinks()->any(WindowLinkFields::window()->is($some->any($wide)));
        self::assertCount(2, $snapshot->sessions()->matching($throughLink));
        self::assertCount(0, $snapshot->windows()->matching($some->all($wide)));
        self::assertCount(1, $snapshot->windows()->matching($some->none($wide->and($editor))));
        self::assertCount(1, $snapshot->panes()->matching(PaneFields::id()->eq(new PaneId('%1'))));
        self::assertCount(2, $snapshot->panes()->matching(PaneFields::placementKind()->eq(PlacementKind::Tiled)));
    }

    public function testExactValuesAndKnownNull(): void
    {
        $panes = GraphFixture::snapshot()->panes();
        self::assertCount(0, $panes->matching(PaneFields::title()->eq('1')));
        self::assertCount(2, $panes->matching(PaneFields::title()->startsWith('0')->and(PaneFields::title()->endsWith('1'))));
        self::assertCount(0, $panes->matching(PaneFields::title()->in()));
        self::assertCount(2, $panes->matching(PaneFields::exitStatus()->isNull()));
        self::assertCount(0, $panes->matching(PaneFields::exitStatus()->eq(0)));
        self::assertCount(1, $panes->matching(PaneFields::currentCommand()->matches(new PcrePattern('/^vi/'))));
        self::assertCount(2, $panes->matching(PaneFields::width()->between(60, 70)));
    }

    public function testEmptyWrongFilterFailsBeforeEvaluation(): void
    {
        $panes = new Selection(Pane::class, []);
        $this->expectException(InvalidArgumentException::class);
        // @phpstan-ignore argument.type (unchecked consumer with the wrong model)
        $panes->matching(SessionFields::name()->eq('work'));
    }

    public function testShortCircuitPreservesUnsupportedAndUnloadedErrors(): void
    {
        $snapshot = GraphFixture::snapshot();
        $unsupported = PaneFields::floating()->eq(true);
        self::assertCount(2, $snapshot->panes()->matching(PaneFields::width()->gte(1)->or($unsupported)));
        $this->expectException(UnsupportedField::class);
        $snapshot->panes()->matching($unsupported->or(PaneFields::width()->gte(1)));
    }

    public function testUnloadedFieldDiffersFromKnownNull(): void
    {
        [$sessions, $links, $panes, $clients] = GraphFixture::rows();
        foreach ($panes as &$row) {
            unset($row['pane_dead_status']);
        }
        unset($row);
        $snapshot = new Snapshot('s', 'g', '3.3a', 1, 2, [], $sessions, $links, $panes, $clients);
        $this->expectException(UnloadedField::class);
        $snapshot->panes()->matching(PaneFields::exitStatus()->isNull());
    }

    public function testKnownAbsentAndEmptyRelations(): void
    {
        $snap = new Snapshot('s', 'g', '3.3a', 1, 2, [], [['session_id' => '$2', 'session_name' => 'empty', 'session_windows' => 0]], [], [], []);
        $child = WindowLinkFields::active()->eq(true);
        self::assertFalse($snap->sessions()->matching(SessionFields::windowLinks()->any($child))->exists());
        self::assertTrue($snap->sessions()->matching(SessionFields::windowLinks()->all($child))->exists());
        self::assertTrue($snap->sessions()->matching(SessionFields::windowLinks()->none($child))->exists());
        $client = new Client($snap, ['client_name' => 'c', 'client_tty' => '', 'client_created' => 1, 'client_pid' => 2, 'session_id' => null]);
        $name = SessionFields::name()->eq('empty');
        self::assertFalse(ClientFields::session()->is($name)->matches($client));
        self::assertTrue(ClientFields::session()->isNot($name)->matches($client));
    }

    public function testUnknownMembershipRaisesForAQuantifier(): void
    {
        [$sessions, $links, $panes, $clients] = GraphFixture::rows();
        array_pop($panes);
        $snap = new Snapshot('s', 'g', '3.3a', 1, 2, [], $sessions, $links, $panes, $clients);
        $this->expectException(IncompleteSnapshot::class);
        $snap->observedWindows()->matching(WindowFields::panes()->none(PaneFields::active()->eq(false)));
    }

    public function testRegexExecutionErrorSurvivesEvaluation(): void
    {
        $pattern = new PcrePattern('/./u');
        $this->expectException(RuntimeException::class);
        $pattern->matches("\xff");
    }

    public function testInvalidPatternFailsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PcrePattern('/[/');
    }
}
