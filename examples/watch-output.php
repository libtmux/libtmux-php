<?php

declare(strict_types=1);

use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;
use LibTmux\Transport\RevoltRunner;

require __DIR__ . '/bootstrap.php';

try {
    $end = Deadline::afterSeconds(5);
    $server = Server::createPrivate(deadline: $end, runner: new RevoltRunner());
    try {
        $code = <<<'PHP'
            $n = (int) fgets(STDIN);
            printf("answer=%d\n", 7 * $n);
            fgets(STDIN);
            PHP;
        $program = Program::argv(PHP_BINARY, '-r', $code);
        $worker = $server->newSession('calculator', $program, $end);
        $session = $server->snapshot($end)->sessions()->one();
        $feed = $server->watchOutput($session, $end);
        try {
            $worker->pane->sendText('6', $end);
            $worker->pane->sendKeys(Key::Enter, $end);
            $tail = "\n";
            $answerLine = '/[\r\n](answer=[0-9]+)\r?\n/';
            while (($chunk = $feed->next($end)) !== null) {
                if ($chunk->paneId->value !== $worker->pane->id->value) {
                    continue;
                }
                $tail .= $chunk->bytes;
                if (preg_match($answerLine, $tail, $match) === 1) {
                    echo $match[1], "\n";
                    return;
                }
                $tail = substr($tail, -32);
            }
            throw new RuntimeException('The feed closed before the answer.');
        } finally {
            $feed->close();
        }
    } finally {
        $server->close();
    }
} catch (UnsupportedFeature $failure) {
    fwrite(STDERR, $failure::class . ': ' . $failure->getMessage() . "\n");
    exit(78);
}
