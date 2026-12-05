<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\BatchState;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Server;
use LibTmux\Support\TmuxVersion;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Program;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase
{
    public function testNamedBufferLifecycleAndPreflight(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $server->newSession('buffers', Program::argv('cat', '-u'));
            $release = $server->snapshot()->release;
            $server->raw(['set-buffer', '-b', 'sentinel', 'keep']);
            if (!TmuxVersion::atLeast($release, '3.4')) {
                foreach ([['delete-buffer', '-b', 'absent'], ['set-buffer', '-b', 'absent', '-n', 'renamed']] as $command) {
                    try {
                        $server->batch([['set-buffer', '-b', 'staged', 'temp'], $command]);
                        self::fail('Unqualified named buffer operation passed preflight.');
                    } catch (UnsupportedFeature) {
                        self::assertSame('keep', $server->raw(['show-buffer', '-b', 'sentinel']));
                    }
                }
                self::assertNotNull($server->socketPath);
                self::assertSame("sentinel\n", TmuxFixture::command($server->socketPath, 'list-buffers', '-F', '#{buffer_name}'));
            } else {
                $server->raw(['set-buffer', '-b', 'staged', 'bytes']);
                $server->raw(['set-buffer', '-b', 'staged', '-n', 'new']);
                self::assertSame('bytes', $server->raw(['show-buffer', '-b', 'new']));
                $server->raw(['delete-buffer', '-b', 'new']);
                try {
                    $server->raw(['delete-buffer', '-b', 'missing']);
                    self::fail('The missing named buffer was accepted.');
                } catch (CommandFailed) {
                    self::assertSame('keep', $server->raw(['show-buffer', '-b', 'sentinel']));
                }
            }
        } finally {
            $server->close();
        }
    }

    public function testShellOutputSplitAndBreakBoundaries(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $first = $server->newSession('boundary', Program::argv('cat', '-u'));
            $release = $server->snapshot()->release;
            if (in_array($release, ['3.3a', '3.4'], true)) {
                try {
                    $server->raw(['run-shell', 'printf hello']);
                    self::fail('Accepted unqualified shell output.');
                } catch (UnsupportedFeature) {
                    self::assertStringNotContainsString('hello', $first->pane->capture());
                }
            } else {
                self::assertSame("hello\n", $server->raw(['run-shell', 'printf hello']));
            }
            $second = $first->pane->splitHorizontal(Program::argv('cat', '-u'), percent: 25);
            $before = $server->snapshot();
            self::assertCount(2, $before->panes());
            $newPane = $before->panes()->filter(static fn($p): bool => $p->id->value === $second->id->value)->one();
            self::assertGreaterThanOrEqual(18, $newPane->width);
            self::assertLessThanOrEqual(21, $newPane->width);
            $break = ['break-pane', '-d', '-s', $second->id->value];
            if ($release === '3.7') {
                try {
                    $server->batch([['set-option', '-g', '@staged', 'yes'], $break]);
                    self::fail('Accepted break-pane on exact 3.7.');
                } catch (UnsupportedFeature) {
                    self::assertSame('', $server->raw(['show-options', '-gqv', '@staged']));
                    self::assertCount(1, $server->snapshot()->windows());
                }
            } else {
                $server->raw($break);
                $missing = $server->batch([['break-pane', '-d', '-s', '%999999'], ['set-option', '-g', '@after', 'yes']]);
                self::assertSame([BatchState::Failed, BatchState::Unstarted], array_column($missing, 'state'));
                self::assertInstanceOf(TargetGone::class, $missing[0]->error);
                self::assertSame('', $server->raw(['show-options', '-gqv', '@after']));
                self::assertCount(2, $server->snapshot()->windows());
            }
        } finally {
            $server->close();
        }
    }
}
