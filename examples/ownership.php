<?php

declare(strict_types=1);

use LibTmux\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

$server = Server::createPrivate();
try {
    $borrowed = Server::connect(socketPath: $server->socketPath);
    $borrowed->close();
    echo "Private tmux server is available.\n";
} finally {
    $server->close();
}
