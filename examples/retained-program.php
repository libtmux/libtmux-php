<?php

declare(strict_types=1);

use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;

require __DIR__ . '/bootstrap.php';

$expected = $argv[1] ?? '42';
$status = 0;
$server = $job = null;
try {
    $end = Deadline::afterSeconds(5);
    $server = Server::createPrivate(deadline: $end);
    // tmux can drop output a program writes right before it exits.
    // This program stays until it reads a line.
    $source = 'echo "42\n"; fgets(STDIN); exit(23);';
    $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $source), $end);
    $job->pane->waitForText('42', $end);
    $job->pane->sendKeys(Key::Enter, $end);
    $result = $job->wait($end);
    // The launcher can return 126 or 127 if it cannot execute the program.
    // Wait or close throws StaleReference if another client replaced the pane,
    // or TargetGone if another client removed it (wait only; close succeeds).
    $matched = in_array($expected, $result->completeLines(), true);
    if ($result->exitCode !== 23 || $result->terminationSignal !== null
        || $result->clipped || !$matched) {
        throw new RuntimeException("Expected the complete line $expected and "
            . 'exit code 23.');
    }
    echo $expected, PHP_EOL;
} catch (UnsupportedFeature $refusal) {
    // tmux older than 3.7 refuses to start the program.
    fwrite(STDERR, $refusal::class . ': ' . $refusal->getMessage() . "\n");
    $status = 78;
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . PHP_EOL);
    $status = 1;
} finally {
    foreach ([$job, $server] as $resource) {
        try {
            $resource?->close();
        } catch (Throwable $cleanup) {
            fprintf(STDERR, "Cleanup failed: %s\n", $cleanup->getMessage());
            if ($status === 0) {
                $status = 70;
            }
        }
    }
}
exit($status);
