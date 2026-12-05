<?php

declare(strict_types=1);

use LibTmux\Model\Pane;
use LibTmux\Query\FilterCodec;
use LibTmux\Query\PaneFields;
use LibTmux\Query\WireProfile;
use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $server->newSession('work', Program::argv('cat', '-u'));
    $panes = $server->snapshot()->panes();
    $active = PaneFields::active()->eq(true);
    foreach (WireProfile::cases() as $profile) {
        $json = FilterCodec::encode($active, $profile);
        $saved = FilterCodec::decode(Pane::class, $json, $profile);
        echo $json, "\n", $panes->matching($saved)->one()->id, "\n";
    }
} finally {
    $server->close();
}
