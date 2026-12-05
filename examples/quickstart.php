<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $session = $server->newSession('work', Program::argv('cat', '-u'));
    echo $session->pane->id->value, PHP_EOL;
} finally {
    $server->close();
}
