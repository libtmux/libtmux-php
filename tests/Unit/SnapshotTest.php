<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Model\Client;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneRow;
use LibTmux\Snapshot;
use LibTmux\Tests\Support\GraphFixture;
use PHPUnit\Framework\TestCase;

final class SnapshotTest extends TestCase
{
    public function testFrozenPhysicalAndContextualRelations(): void
    {
        $graph = GraphFixture::snapshot();
        self::assertTrue($graph->complete());
        self::assertCount(2, $graph->sessions());
        self::assertCount(3, $graph->windowLinks());
        self::assertCount(1, $graph->windows());
        self::assertCount(2, $graph->panes());
        self::assertSame(['%0', '%1', '%0', '%1', '%0', '%1'], $graph->paneRows()->map(static fn(PaneRow $row): string => $row->pane->id->value));
        $rows = $graph->paneRows()->toArray();
        self::assertSame($rows[0]->pane, $rows[4]->pane);
        self::assertSame(0, $rows[0]->link->index);
        self::assertSame(4, $rows[2]->link->index);
        self::assertFalse($rows[2]->link->active);
        self::assertSame($rows[0]->pane->window(), $rows[4]->link->window());
        self::assertSame('generation-1', $rows[0]->pane->ref->generation);
    }

    public function testIncompleteMembershipCannotEstablishCardinality(): void
    {
        [$sessions, $links, $panes, $clients] = GraphFixture::rows();
        array_pop($panes);
        $panes[2]['pane_title'] = 'changed';
        $graph = new Snapshot('test', 'g', '3.3a', 1.0, 2.0, [], $sessions, $links, $panes, $clients);
        self::assertFalse($graph->complete());
        self::assertCount(2, $graph->observedPanes());
        self::assertCount(2, $graph->diagnostics);
        $this->expectException(IncompleteSnapshot::class);
        $graph->observedWindows()->one()->panes()->oneOrNull();
    }

    public function testLayoutAndPaneListMustIdentifyTheSameMembers(): void
    {
        [$sessions, $links, $panes, $clients] = GraphFixture::rows();
        foreach ($panes as &$pane) {
            if ($pane['pane_id'] === '%0') {
                $pane['pane_id'] = '%2';
            }
        }
        unset($pane);
        $graph = new Snapshot('test', 'g', '3.3a', 1.0, 2.0, [], $sessions, $links, $panes, $clients);
        self::assertFalse($graph->complete());
        self::assertStringContainsString('layout', implode(' ', $graph->diagnostics));
        $this->expectException(IncompleteSnapshot::class);
        $graph->windows()->one()->panes()->one();
    }

    public function testClientChurnLeavesProvenPaneMembershipAvailable(): void
    {
        [$sessions, $links, $panes] = GraphFixture::rows();
        $client = ['client_name' => 'tty', 'client_pid' => 42, 'client_created' => 1, 'client_tty' => '/dev/pts/4', 'session_id' => '$0'];
        $graph = new Snapshot('test', 'g', '3.3a', 1, 2, [], $sessions, $links, $panes, [$client, $client]);
        self::assertFalse($graph->complete());
        self::assertFalse($graph->complete(Client::class));
        self::assertTrue($graph->complete(Pane::class));
        self::assertCount(2, $graph->windows()->one()->panes());
        $this->expectException(IncompleteSnapshot::class);
        $graph->clients()->one();
    }
}
