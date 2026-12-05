<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $first = $server->newSession('work', Program::argv('cat', '-u'));
    $first->pane->splitHorizontal(Program::argv('cat', '-u'));
    $window = $server->snapshot()->windows()->one();
    $root = $window->layout->root;
    echo $root->type, ' split with ', count($root->children), " panes\n";
    echo $window->panes()->first()?->placementKind()->value, "\n";
} finally {
    $server->close();
}
