<?php

declare(strict_types=1);

use LibTmux\Query\PaneFields;
use LibTmux\Query\Pushdown;
use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $server->newSession('work', Program::argv('cat', '-u'));
    $query = $server->queryPanes()->matching(PaneFields::width()->gte(40));
    echo $query->explain()->nativePredicate, "\n";
    echo $query->fetch(Pushdown::Require)->one()->id, "\n";
} finally {
    $server->close();
}
