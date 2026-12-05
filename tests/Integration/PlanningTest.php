<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\UnsupportedField;
use LibTmux\Model\Pane;
use LibTmux\Query\Filter;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\Pushdown;
use LibTmux\Query\WindowFields;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Program;
use PHPUnit\Framework\TestCase;

final class PlanningTest extends TestCase
{
    public function testDifferentialEvaluationAndCompleteRelations(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $first = $server->newSession('plans', Program::argv('cat', '-u'));
            $first->pane->splitHorizontal(Program::argv('cat', '-u'), percent: 30);
            $width = PaneFields::width()->gte(40);
            $local = PaneFields::title()->matches(new PcrePattern('/.*/'));
            $relations = PaneFields::window()->is(WindowFields::panes()->all(PaneFields::width()->gte(10)));
            foreach ([
                $width, PaneFields::width()->eq(24), $width->not(), $width->or(PaneFields::active()->eq(true)),
                $width->and($local), $local->and($width), $width->or($local), $local->not(),
                PaneFields::width()->gte(9007199254740992), $relations, Filter::allOf(Pane::class), Filter::anyOf(Pane::class),
            ] as $predicate) {
                $query = $server->queryPanes()->matching($predicate);
                $expected = $query->fetch(Pushdown::Never)->map(static fn(Pane $p): string => $p->id->value);
                $auto = $query->fetch();
                self::assertSame($expected, $auto->map(static fn(Pane $p): string => $p->id->value));
                foreach ($auto as $row) {
                    self::assertCount(2, $row->window()->panes());
                }
            }
            self::assertNotNull($server->queryPanes()->matching($width->and($local))->explain()->nativePredicate);
            self::assertNull($server->queryPanes()->matching($local->and($width))->explain()->nativePredicate);
            self::assertNull($server->queryPanes()->matching($width->or($local))->explain()->nativePredicate);
            $clauses = array_fill(0, 128, $width);
            $wideOr = $server->queryPanes()->matching(Filter::anyOf(Pane::class, ...$clauses));
            self::assertFalse($wideOr->explain(Pushdown::Require)->eligible);
            self::assertSame($wideOr->fetch(Pushdown::Never)->count(), $wideOr->fetch()->count());
            $wideAnd = $server->queryPanes()->matching(Filter::allOf(Pane::class, ...$clauses));
            self::assertNotNull($wideAnd->explain()->nativePredicate);
            self::assertFalse($wideAnd->explain(Pushdown::Require)->eligible);
            self::assertSame($wideAnd->fetch(Pushdown::Never)->count(), $wideAnd->fetch()->count());
            if ($server->snapshot()->release === '3.3a') {
                $unknown = PaneFields::floating()->eq(true);
                $never = PaneFields::width()->gt(9999);
                foreach ([Pushdown::Never, Pushdown::Auto] as $policy) {
                    self::assertCount(0, $server->queryPanes()->matching($never->and($unknown))->fetch($policy));
                    try {
                        $server->queryPanes()->matching($unknown->and($never))->fetch($policy);
                        self::fail('Native prefilter hid an availability error.');
                    } catch (UnsupportedField $e) {
                        self::assertStringContainsString('pane_floating_flag', $e->getMessage());
                    }
                }
            }
        } finally {
            $server->close();
        }
    }
}
