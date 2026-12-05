<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\BatchState;
use LibTmux\Exception\TimedOut;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\Pushdown;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\TestCase;

final class DispatchTest extends TestCase
{
    public function testLostBatchReplyIsNeverReplayed(): void
    {
        $native = new SymfonyCommandRunner();
        $state = new class {
            public bool $armed = false;
            public int $mutations = 0;
            public int $calls = 0;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $policy) use ($native, $state): CommandResult {
            ++$state->calls;
            $result = $native->run($argv, $deadline, $env, $stdin, $cancelled, $policy);
            if ($state->armed && in_array('if-shell', $argv, true) && ++$state->mutations === 2) {
                throw new TimedOut('Test transport lost the reply.', DispatchState::Started);
            }

            return $result;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $server->newSession('receipts', Program::argv('cat', '-u'));
            $snapshot = $server->snapshot();
            $calls = $state->calls;
            $query = $server->queryPanes()->matching(PaneFields::title()->matches(new PcrePattern('/ready/')));
            self::assertNull($query->explain()->nativePredicate);
            try {
                $query->fetch(Pushdown::Require);
                self::fail('PCRE was treated as a native predicate.');
            } catch (\LibTmux\Exception\UnsupportedPushdown) {
                self::assertCount(1, $snapshot->sessions()->one()->windowLinks()->one()->window()->panes());
                self::assertSame($calls, $state->calls);
            }
            $commands = array_map(static fn(string $v): array => ['set-option', '-g', '@stage', $v], ['one', 'two', 'three']);
            $cancelled = $server->batch($commands, cancelled: static fn(): bool => true);
            self::assertSame(array_fill(0, 3, BatchState::Unstarted), array_column($cancelled, 'state'));
            $state->armed = true;
            $receipts = $server->batch($commands);
            $state->armed = false;
            self::assertSame([BatchState::Completed, BatchState::Unknown, BatchState::Unstarted], array_column($receipts, 'state'));
            self::assertSame(2, $state->mutations);
            self::assertSame("two\n", $server->raw(['show-options', '-gqv', '@stage']));
        } finally {
            $server->close();
        }
    }
}
