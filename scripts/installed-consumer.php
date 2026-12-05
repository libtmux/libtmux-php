<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use LibTmux\Model\Pane;
use LibTmux\Query\FilterCodec;
use LibTmux\Query\PaneFields;
use LibTmux\Query\Pushdown;
use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;
use LibTmux\Transport\SymfonyCommandRunner;

require __DIR__ . '/vendor/autoload.php';

$packageDirectory = realpath(__DIR__ . '/vendor/libtmux/libtmux-php');
$source = (new ReflectionClass(Server::class))->getFileName();
if ($source === false || $packageDirectory === false || !str_starts_with($source, $packageDirectory . '/')) {
    throw new RuntimeException('Server must load from the installed package.');
}
if (isset($argv[1])) {
    $packages = json_decode(file_get_contents(__DIR__ . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    $package = array_find($packages, static fn(array $package): bool => $package['name'] === 'libtmux/libtmux-php');
    if (InstalledVersions::getReference('libtmux/libtmux-php') !== $argv[1] || ($package['installation-source'] ?? null) !== 'dist') {
        throw new RuntimeException('The installed distribution must resolve to the selected commit.');
    }
}
if (InstalledVersions::isInstalled('phpunit/phpunit') || InstalledVersions::isInstalled('phpstan/phpstan')) {
    throw new RuntimeException('The consumer installed development packages.');
}
if (getenv('LIBTMUX_CONSUMER_PROCESS') === false && InstalledVersions::isInstalled('symfony/process')) {
    throw new RuntimeException('The plain consumer installed Symfony Process.');
}
$executable = getenv('LIBTMUX_TEST_TMUX');
$executable = is_string($executable) && trim($executable) !== '' ? $executable : 'tmux';
foreach (['TMUX', 'TMUX_PANE', 'LIBTMUX_SOCKET', 'LIBTMUX_SOCKET_PATH', 'LIBTMUX_SOCKET_NAME'] as $selector) {
    putenv($selector);
    unset($_SERVER[$selector], $_ENV[$selector]);
}
$owned = Server::createPrivate(executable: $executable);
$socket = $owned->socketPath;
try {
    $session = $owned->newSession('consumer', Program::argv('cat', '-u'));
    $snapshot = $owned->snapshot();
    $filter = FilterCodec::decode(Pane::class, FilterCodec::encode(PaneFields::active()->eq(true)));
    $pane = $snapshot->panes()->matching($filter)->one();
    if ($pane->id->value !== $session->pane->id->value) {
        throw new RuntimeException('The snapshot selected a different pane from the session receipt.');
    }
    $split = $owned->pane($pane->ref)->splitHorizontal(Program::argv('cat', '-u'), percent: 35);
    $split->sendText('installed consumer');
    $split->sendKeys(Key::Enter);
    $split->waitForText('installed consumer', Deadline::afterSeconds(3));
    if (!str_contains($split->capture(), 'installed consumer') || $owned->queryPanes()->matching(PaneFields::width()->gte(1))->fetch(Pushdown::Require)->count() !== 2) {
        throw new RuntimeException('The installed split, capture or pane query did not match.');
    }
    echo 'PHP ', PHP_VERSION, ', tmux daemon ', $snapshot->release, "\n";
    $borrowed = Server::connect(socketPath: $socket, executable: $executable, runner: new SymfonyCommandRunner());
    try {
        if ($borrowed->snapshot()->release !== $snapshot->release) {
            throw new RuntimeException('The legacy runner did not reach the owned daemon.');
        }
    } finally {
        $borrowed->close();
    }
    clearstatcache(true, $socket);
    if (!file_exists($socket)) {
        throw new RuntimeException('Closing the borrowed handle removed the owned socket.');
    }
} finally {
    $owned->close();
}
clearstatcache(true, $socket);
if (file_exists($socket)) {
    throw new RuntimeException('Owned socket survived cleanup.');
}
echo "Installed consumer selected, split, sent, captured and closed its private server.\n";
