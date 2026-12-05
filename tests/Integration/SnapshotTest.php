<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Model\FloatingPlacement;
use LibTmux\Model\PaneRow;
use LibTmux\Query\PaneFields;
use LibTmux\Query\Pushdown;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use PHPUnit\Framework\TestCase;

final class SnapshotTest extends TestCase
{
    public function testFrozenLinkedRowsAndNativePlans(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        $path = $server->socketPath;
        self::assertNotNull($path);
        try {
            self::assertCount(0, $server->snapshot()->sessions());
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'alpha', '-x', '160', '-y', '24', 'cat', '-u');
            TmuxFixture::command($path, 'split-window', '-h', '-l', '30', '-t', '%0', 'cat', '-u');
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'beta', 'cat', '-u');
            TmuxFixture::command($path, 'link-window', '-s', '@0', '-t', '=alpha:7');
            TmuxFixture::command($path, 'link-window', '-s', '@0', '-t', '=beta:3');
            $snapshot = $server->snapshot();
            self::assertCount(3, $snapshot->panes());
            self::assertCount(4, $snapshot->windowLinks());
            self::assertCount(7, $snapshot->paneRows());
            $shared = $snapshot->paneRows()->filter(static fn(PaneRow $row): bool => $row->pane->id->value === '%0');
            self::assertCount(3, $shared);
            self::assertSame($shared->toArray()[0]->pane, $shared->toArray()[2]->pane);
            $query = $server->queryPanes()->matching(PaneFields::width()->gte(65));
            $local = $query->fetch(Pushdown::Never)->map(static fn($pane): string => $pane->id->value);
            foreach ([Pushdown::Auto, Pushdown::Require] as $policy) {
                self::assertSame($local, $query->fetch($policy)->map(static fn($pane): string => $pane->id->value));
            }
            TmuxFixture::command($path, 'move-window', '-s', '=alpha:7', '-t', '=alpha:8');
            TmuxFixture::command($path, 'kill-pane', '-t', '%1');
            $later = $server->snapshot();
            self::assertCount(2, $later->panes());
            self::assertCount(3, $snapshot->panes());
            self::assertContains(7, $snapshot->windowLinks()->map(static fn($link): int => $link->index));
            self::assertContains(8, $later->windowLinks()->map(static fn($link): int => $link->index));
            $server->close();
            self::assertCount(2, $shared->toArray()[0]->link->window()->panes());
        } finally {
            $server->close();
        }
    }

    public function testModernPlacementsWhenAvailable(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $path = $server->socketPath;
            self::assertNotNull($path);
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'geometry', 'cat', '-u');
            $snapshot = $server->snapshot();
            if (version_compare($snapshot->release, '3.8', '<')) {
                self::assertNotInstanceOf(FloatingPlacement::class, $snapshot->panes()->one()->placement);

                return;
            }
            TmuxFixture::command($path, 'new-pane', '-O', '-x', '30', '-y', '9', '-t', '%0', 'cat', '-u');
            $updated = $server->snapshot();
            $placement = $updated->panes()->matching(PaneFields::floating()->eq(true))->one()->placement;
            self::assertInstanceOf(FloatingPlacement::class, $placement);
            self::assertSame(28, $placement->geometry->width);
            self::assertSame(7, $placement->geometry->height);
            self::assertTrue($placement->modal);
            self::assertGreaterThanOrEqual(0, $placement->z);
            self::assertStringStartsWith('{"V":2', $updated->windows()->one()->layout->raw);
        } finally {
            $server->close();
        }
    }
}
