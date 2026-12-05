<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneId;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ExactTargetTest extends TestCase
{
    public function testOwnedAndBorrowedIdentities(): void
    {
        $binary = TmuxFixture::executable();
        $owner = Server::createPrivate($binary);
        self::assertNotNull($owner->socketPath);
        $other = Server::createPrivate($binary);
        $borrower = Server::connect(socketPath: $owner->socketPath, executable: $binary);
        try {
            TmuxFixture::command($owner->socketPath, 'new-session', '-d', '-s', 'first', 'cat', '-u');
            $pane = $owner->snapshot()->panes()->one();
            self::assertSame($owner->pane($pane->id)->capture(), $owner->pane($pane->ref)->capture());
            try {
                $other->pane($pane->ref);
                self::fail('Accepted a reference from another origin.');
            } catch (WrongOrigin $error) {
                self::assertStringContainsString('another endpoint', $error->getMessage());
            }
            try {
                $borrower->pane($borrower->snapshot()->panes()->one()->ref)->capture();
                self::fail('A borrowed handle claimed generation certainty.');
            } catch (UnverifiableTarget $error) {
                self::assertStringContainsString('lifetime', $error->getMessage());
            }
            $this->expectException(TargetGone::class);
            $owner->pane(new PaneId('%999999'))->capture();
        } finally {
            $borrower->close();
            $other->close();
            $owner->close();
        }
    }

    public function testReplacementReusesIdAndPreservesSentinel(): void
    {
        $binary = TmuxFixture::executable();
        $owner = Server::createPrivate($binary);
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $replacement = new Process([$binary, '-D', '-f', '/dev/null', '-S', $path], env: TmuxFixture::environment(), timeout: null);
        try {
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'original', 'cat', '-u');
            $ref = $owner->snapshot()->panes()->one()->ref;
            self::assertSame('%0', $ref->id->value);
            self::assertTrue(unlink($path));
            $replacement->start();
            $end = hrtime(true) + 3_000_000_000;
            do {
                clearstatcache(true, $path);
                if (file_exists($path)) {
                    break;
                }
                usleep(1000);
            } while ($replacement->isRunning() && hrtime(true) < $end);
            self::assertSame("%0\n", TmuxFixture::command($path, 'new-session', '-d', '-P', '-F', '#{pane_id}', '-s', 'replacement', 'cat', '-u'));
            TmuxFixture::command($path, 'select-pane', '-t', '%0', '-T', 'untouched');
            $before = TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0');
            try {
                $owner->pane($ref)->sendText('stale input');
                self::fail('The old reference reached the replacement pane.');
            } catch (StaleReference $failure) {
                self::assertStringContainsString('generation', $failure->getMessage());
            }
            self::assertSame("untouched\n", TmuxFixture::command($path, 'display-message', '-p', '-t', '%0', '#{pane_title}'));
            self::assertSame($before, TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'));
            $owner->close();
            self::assertTrue($replacement->isRunning());
        } finally {
            $owner->close();
            $replacement->stop(0.25);
            clearstatcache(true, $path);
            if (file_exists($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            }
        }
    }
}
