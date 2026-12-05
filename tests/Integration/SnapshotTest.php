<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Support\TmuxVersion;
use LibTmux\Model\FloatingPlacement;
use LibTmux\Model\PaneRow;
use LibTmux\Exception\UnloadedField;
use LibTmux\Query\WindowFields;
use LibTmux\Tests\Support\GraphFixture;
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

    public function testZoomedLinkedWindowRetainsHiddenPanesAndFrozenViews(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        $path = $server->socketPath;
        self::assertNotNull($path);
        try {
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'first', 'cat', '-u');
            TmuxFixture::command($path, 'split-window', '-h', '-d', '-t', '%0', 'cat', '-u');
            TmuxFixture::command($path, 'link-window', '-s', '@0', '-t', '$0:4');
            $saved = rtrim(TmuxFixture::command($path, 'display-message', '-p', '-t', '%0', '#{window_layout}'), "\n");
            $before = $server->snapshot();
            TmuxFixture::command($path, 'resize-pane', '-Z', '-t', '%0');
            $visible = rtrim(TmuxFixture::command($path, 'display-message', '-p', '-t', '%0', '#{window_visible_layout}'), "\n");
            self::assertNotSame($saved, $visible);
            $zoom = $server->snapshot();
            TmuxFixture::command($path, 'resize-pane', '-Z', '-t', '%0');
            $restored = $server->snapshot();
        } finally {
            $server->close();
        }

        foreach ([$before, $restored] as $normal) {
            $window = $normal->windows()->one();
            self::assertFalse($window->zoomed());
            self::assertSame($saved, $window->layout->raw);
            self::assertSame($saved, $window->visibleLayout()->raw);
        }
        $window = $zoom->windows()->matching(WindowFields::zoomed()->eq(true))->one();
        self::assertTrue($window->zoomed());
        self::assertSame($saved, $window->layout->raw);
        self::assertSame($visible, $window->visibleLayout()->raw);
        self::assertSame('%0', $window->visibleLayout()->root->paneId?->value);
        self::assertSame(['%0', '%1'], $window->panes()->map(static fn($pane): string => $pane->id->value));
        self::assertCount(4, $zoom->paneRows());
    }

    public function testOlderWindowProjectionsLeaveTheVisibleLayoutAndZoomUnloaded(): void
    {
        $window = GraphFixture::snapshot()->windows()->one();
        self::assertCount(2, $window->panes());
        foreach ([$window->zoomed(...), $window->visibleLayout(...)] as $read) {
            try {
                $read();
                self::fail('A legacy projection supplied an unobserved window field.');
            } catch (UnloadedField $failure) {
                self::assertStringContainsString('omitted', $failure->getMessage());
            }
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
            if (!TmuxVersion::atLeast($snapshot->release, '3.8')) {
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
