<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$server = Server::createPrivate();
try {
    $server->newSession('work', Program::argv('cat', '-u'));
    $observed = $server->snapshot()->panes()->one();
    $code = <<<'PHP'
        $line = fgets(STDIN);
        echo "reply=", $line;
        fgets(STDIN);
        PHP;
    $worker = Program::argv(PHP_BINARY, '-r', $code);
    $right = $server->pane($observed->ref)->splitHorizontal($worker);
    $right->sendText('ready');
    $right->sendKeys(Key::Enter);
    $right->waitForText('reply=ready', Deadline::afterSeconds(2));
    echo "Captured reply=ready on $right->id\n";
} finally {
    $server->close();
}
