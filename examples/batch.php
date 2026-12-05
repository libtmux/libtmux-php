<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $server->newSession('work', Program::argv('cat', '-u'));
    $items = $server->batch([
        ['set-option', '-g', '@project', 'work'],
        ['show-options', '-gqv', '@project'],
    ]);
    echo $items[1]->state->value, ' ', $items[1]->result?->stdout;
} finally {
    $server->close();
}
