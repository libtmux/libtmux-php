<?php

declare(strict_types=1);

use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\Model\WindowLink;
use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $program = Program::argv('cat', '-u');
    $server->newSession('other', $program);
    $server->newSession('work', $program);

    $snapshot = $server->snapshot();
    $session = $snapshot->sessions()
        ->filter(static fn(Session $session): bool => $session->name === 'work')
        ->one();
    $link = $session->windowLinks()
        ->filter(static fn(WindowLink $link): bool => $link->active)
        ->one();
    $pane = $link->window()->panes()
        ->filter(static fn(Pane $pane): bool => $pane->active)
        ->one();
    echo $pane->id->value, " is active in $session->name\n";
} finally {
    $server->close();
}
