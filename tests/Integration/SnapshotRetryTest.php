<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Query\PaneFields;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SnapshotRetryTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSnapshotRetriesWhenTwoPanesExchangePlaces(bool $sameWindow): void
    {
        $real = new SymfonyCommandRunner();
        $state = new class {
            public ?string $swapAtSocket = null;
            public int $lists = 0;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $policy) use ($real, $state): CommandResult {
            $reply = $real->run($argv, $deadline, $env, $stdin, $cancelled, $policy);
            $branch = $argv[count($argv) - 2] ?? '';
            if (str_starts_with($branch, CommandEncoding::branch(['list-windows']) . ' ')) {
                ++$state->lists;
                if ($state->swapAtSocket !== null) {
                    TmuxFixture::command($state->swapAtSocket, 'swap-pane', '-d', '-s', '%0', '-t', '%1');
                    $state->swapAtSocket = null;
                }
            }

            return $reply;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $alpha = $server->newSession('alpha', Program::argv('cat', '-u'));
            if ($sameWindow) {
                $alpha->pane->splitHorizontal(Program::argv('cat', '-u'), percent: 30);
            } else {
                $server->newSession('beta', Program::argv('cat', '-u'));
            }
            $state->swapAtSocket = $server->socketPath;
            $snapshot = $server->snapshot();
            self::assertSame(2, $state->lists);
            foreach ($snapshot->windows() as $window) {
                $root = $window->layout->root;
                foreach ($root->children ?: [$root] as $leaf) {
                    self::assertNotNull($leaf->paneId);
                    $pane = $window->panes()->matching(PaneFields::id()->eq($leaf->paneId))->one();
                    self::assertSame($leaf->geometry->left, $pane->placement->geometry->left);
                }
            }
        } finally {
            $server->close();
        }
    }

    public function testChangingRowsRespectTheAttemptBoundAndPartialOptIn(): void
    {
        $real = new SymfonyCommandRunner();
        $state = new class {
            public int $remaining = 1;
            public int $lists = 0;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $policy) use ($real, $state): CommandResult {
            $reply = $real->run($argv, $deadline, $env, $stdin, $cancelled, $policy);
            if (isset($argv[count($argv) - 2]) && str_starts_with($argv[count($argv) - 2], CommandEncoding::branch(['list-panes']) . ' ')) {
                ++$state->lists;
                if ($state->remaining > 0) {
                    --$state->remaining;

                    return new CommandResult($argv, 0, $reply->stdout . $reply->stdout, '', $reply->durationSeconds);
                }
            }

            return $reply;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $server->newSession('retry', Program::argv('cat', '-u'));
            self::assertCount(1, $server->snapshot()->panes());
            self::assertSame(2, $state->lists);
            $state->remaining = 6;
            try {
                $server->snapshot();
                self::fail('Incomplete rows established global membership.');
            } catch (IncompleteSnapshot $error) {
                self::assertStringContainsString('Duplicate pane', $error->getMessage());
            }
            self::assertSame(5, $state->lists);
            $partial = $server->snapshot(partial: true);
            self::assertSame(8, $state->lists);
            self::assertFalse($partial->complete());
            self::assertCount(1, $partial->observedPanes());
            $this->expectException(IncompleteSnapshot::class);
            $partial->panes()->one();
        } finally {
            $server->close();
        }
    }
}
