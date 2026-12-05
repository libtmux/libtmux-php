<?php

declare(strict_types=1);

use LibTmux\Exception\StaleReference;
use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$first = Server::createPrivate();
try {
    $next = Server::createPrivate();
    try {
        $first->newSession('first', Program::argv('cat', '-u'));
        $code = 'echo "replacement ready\n"; fgets(STDIN);';
        $next->newSession('next', Program::argv(PHP_BINARY, '-r', $code));
        $socket = $first->socketPath
            ?? throw new RuntimeException('Missing owned socket.');
        $alias = dirname($socket) . '/current';
        link($socket, $alias);
        $borrowed = Server::connect(socketPath: $alias);
        try {
            $saved = $borrowed->snapshot()->panes()->one()->ref;
            $replacement = $next->socketPath
                ?? throw new RuntimeException('Missing replacement socket.');
            link($replacement, $alias . '.next');
            rename($alias . '.next', $alias);
            try {
                $borrowed->pane($saved)->capture();
            } catch (StaleReference) {
                $current = $borrowed->snapshot()->panes()->one();
                $pane = $borrowed->pane($current->ref);
                $end = Deadline::afterSeconds(2);
                $pane->waitForText('replacement ready', $end);
                printf(
                    "The endpoint changed. Selected %s on the new server.\n",
                    $current->id,
                );
            }
        } finally {
            $borrowed->close();
            unlink($alias);
        }
    } finally {
        $next->close();
    }
} finally {
    $first->close();
}
