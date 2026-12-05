<?php

declare(strict_types=1);

namespace LibTmux\Tests\Support;

use LibTmux\Snapshot;

/** @phpstan-import-type Row from Snapshot */
final class GraphFixture
{
    /**
     * Two sessions share one physical window. Session $0 links it at two indexes.
     * @return array{list<Row>, list<Row>, list<Row>, list<Row>}
     */
    public static function rows(): array
    {
        $sessions = [
            ['session_id' => '$0', 'session_name' => 'work', 'session_windows' => 2],
            ['session_id' => '$1', 'session_name' => 'shared', 'session_windows' => 1],
        ];
        $window = [
            'window_id' => '@0', 'window_name' => 'editor', 'window_width' => 131,
            'window_height' => 24, 'window_panes' => 2,
            'window_layout' => 'e1b6,131x24,0,0{60x24,0,0,0,70x24,61,0,1}',
        ];
        $body = substr($window['window_layout'], 5);
        $checksum = 0;
        foreach (str_split($body) as $byte) {
            $checksum = ((($checksum >> 1) | (($checksum & 1) << 15)) + ord($byte)) & 65535;
        }
        $window['window_layout'] = sprintf('%04x,%s', $checksum, $body);
        $links = $panes = [];
        foreach ([['$0', 0, true], ['$0', 4, false], ['$1', 1, true]] as [$sid, $index, $active]) {
            $link = ['session_id' => $sid, 'window_index' => $index, 'window_active' => $active] + $window;
            $links[] = $link;
            foreach ([['%0', 60, 'vim', 0, true], ['%1', 70, 'sh', 61, false]] as [$pid, $width, $cmd, $left, $focused]) {
                $panes[] = [
                    'window_id' => '@0', 'session_id' => $sid, 'window_index' => $index,
                    'window_active' => $active, 'pane_id' => $pid, 'pane_width' => $width,
                    'pane_height' => 24, 'pane_current_command' => $cmd, 'pane_left' => $left,
                    'pane_top' => 0, 'pane_active' => $focused, 'pane_dead' => false,
                    'pane_title' => '01', 'pane_dead_status' => null,
                ];
            }
        }

        return [$sessions, $links, $panes, []];
    }

    public static function snapshot(): Snapshot
    {
        return new Snapshot('test', 'generation-1', '3.3a', 1.0, 2.0, [], ...self::rows());
    }
}
