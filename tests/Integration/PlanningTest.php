<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use Closure;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Exception\UnsupportedField;
use LibTmux\Model\Pane;
use LibTmux\Query\Filter;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\Pushdown;
use LibTmux\Query\WindowFields;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\SyncCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PlanningTest extends TestCase
{
    #[TestWith([Pushdown::Auto])]
    #[TestWith([Pushdown::Require])]
    public function testQueryRecapturesAfterTheLastSessionDisappears(Pushdown $policy): void
    {
        $runner = self::nativeListingRunner(static function (string $socket): null {
            TmuxFixture::command($socket, 'kill-session', '-t', '=last');

            return null;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $server->newSession('last', Program::argv('cat', '-u'));
            $query = $server->queryPanes()->matching(PaneFields::width()->gte(1));
            try {
                self::assertCount(0, $query->fetch($policy));
            } catch (CommandFailed $failure) {
                self::fail('The query leaked a command failure: ' . json_encode($failure->diagnostics(), JSON_THROW_ON_ERROR));
            }
            try {
                $server->raw(['list-panes', '-a', '-F', '#{pane_id}']);
                self::fail('A raw pane listing against an empty daemon succeeded.');
            } catch (CommandFailed $failure) {
                self::assertSame(['stdout' => '', 'stderr' => "no current target\n"], $failure->diagnostics());
            }
        } finally {
            $server->close();
        }
    }

    #[TestWith([1, "partial reply\n", "no current target\n"])]
    #[TestWith([1, '', "no current target\nanother error\n"])]
    #[TestWith([2, '', "no current target\n"])]
    public function testUnrelatedNativeListingFailuresKeepTheirDiagnostics(int $exitCode, string $stdout, string $stderr): void
    {
        $runner = self::nativeListingRunner(static fn(string $socket, Deadline $deadline, array $argv): CommandResult => new CommandResult($argv, $exitCode, $stdout, $stderr, 0.0));
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $server->newSession('query', Program::argv('cat', '-u'));
            try {
                $server->queryPanes()->matching(PaneFields::width()->gte(1))->fetch();
                self::fail('The query suppressed a command failure.');
            } catch (CommandFailed $failure) {
                self::assertSame(DispatchState::Replied, $failure->dispatch);
                self::assertSame($exitCode, $failure->exitCode);
                self::assertSame(['stdout' => $stdout, 'stderr' => $stderr], $failure->diagnostics());
            }
        } finally {
            $server->close();
        }
    }

    public function testQueryRecapturesAfterASharedWindowIsUnlinked(): void
    {
        $checks = 0;
        $runner = self::nativeListingRunner(static function (string $socket) use (&$checks): null {
            if (++$checks === 1) {
                TmuxFixture::command($socket, 'unlink-window', '-t', '=beta:3');
            }

            return null;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $server->newSession('alpha', Program::argv('cat', '-u'));
            $server->newSession('beta', Program::argv('cat', '-u'));
            TmuxFixture::command($socket, 'link-window', '-s', '@0', '-t', '=beta:3');

            $panes = $server->queryPanes()->matching(PaneFields::width()->gte(1))->fetch();
            self::assertSame(['%0', '%1'], $panes->map(static fn(Pane $pane): string => $pane->id->value));
            self::assertSame(2, $checks);
        } finally {
            $server->close();
        }
    }

    public function testRepeatedActivePaneChangesUseTheSameDeadlineAndStopAfterThreeAttempts(): void
    {
        $checks = 0;
        $deadline = Deadline::afterSeconds(5);
        $runner = self::nativeListingRunner(static function (string $socket, Deadline $checkDeadline) use (&$checks, $deadline): null {
            self::assertSame($deadline, $checkDeadline);
            TmuxFixture::command($socket, 'select-pane', '-t', ++$checks % 2 === 1 ? '%1' : '%0');

            return null;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $first = $server->newSession('query', Program::argv('cat', '-u'));
            $first->pane->splitHorizontal(Program::argv('cat', '-u'));
            TmuxFixture::command($socket, 'select-pane', '-t', '%0');

            try {
                $server->queryPanes()->matching(PaneFields::active()->eq(true))->fetch(deadline: $deadline);
                self::fail('The query accepted candidates after repeated pane changes.');
            } catch (IncompleteSnapshot) {
                self::assertSame(3, $checks);
            }
        } finally {
            $server->close();
        }
    }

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

    /** @param Closure(string, Deadline, non-empty-list<string>): (CommandResult|null) $before */
    private static function nativeListingRunner(Closure $before): CallbackRunner
    {
        $real = new SyncCommandRunner();
        $listing = CommandEncoding::branch(['list-panes', '-a', '-f']) . ' ';

        return new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($real, $listing, $before): CommandResult {
            if (str_starts_with($argv[count($argv) - 2] ?? '', $listing)) {
                $socketIndex = array_search('-S', $argv, true);
                self::assertIsInt($socketIndex);
                $socket = $argv[$socketIndex + 1] ?? null;
                self::assertNotNull($socket);
                $reply = $before($socket, $deadline, $argv);
                if ($reply !== null) {
                    return $reply;
                }
            }

            return $real->run($argv, $deadline, $env, $stdin, $cancelled, $output);
        });
    }
}
