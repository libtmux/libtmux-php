<?php

declare(strict_types=1);

use LibTmux\Server;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $borrowed = Server::connect(socketPath: $server->socketPath);
    try {
        $sessions = $borrowed->snapshot()->sessions()->count();
        echo $borrowed->endpointSource, " socket, $sessions sessions\n";
    } finally {
        $borrowed->close();
    }
} finally {
    $server->close();
}
