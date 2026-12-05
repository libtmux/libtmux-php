<?php

declare(strict_types=1);

use LibTmux\Query\PaneFields;
use LibTmux\Query\SessionFields;
use LibTmux\Query\WindowFields;
use LibTmux\Query\WindowLinkFields;
use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $first = $server->newSession('first', Program::argv('cat', '-u'));
    $second = $server->newSession('second', Program::argv('cat', '-u'));
    $pane = PaneFields::id()->eq($first->pane->id);
    $snapshot = $server->snapshot();
    $window = $snapshot->panes()->matching($pane)->one()->window();
    $destination = $snapshot->sessionById($second->id);
    $server->linkWindow($window->id, $first->id, 5);
    $server->linkObservedWindow($window->ref, $destination->ref, 7);
    $snapshot = $server->snapshot();
    $link = WindowLinkFields::window()->is(WindowFields::panes()->any($pane));
    $containingPane = SessionFields::windowLinks()->any($link);
    $sessions = $snapshot->sessions()->matching($containingPane)->count();
    echo "$sessions sessions contain the first pane\n";
    printf(
        "%d physical panes, %d pane rows\n",
        $snapshot->panes()->count(),
        $snapshot->paneRows()->count(),
    );
} finally {
    $server->close();
}
