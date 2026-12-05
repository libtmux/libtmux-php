<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';
$root = dirname(__DIR__);
$directory = sys_get_temp_dir() . '/libtmux-static-' . bin2hex(random_bytes(8));
mkdir($directory, 0o700);
$file = $directory . '/consumer.php';
try {
    copy($root . '/tests/Static/wrong-model.php.fixture', $file);
    $check = new Process([PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=json', '-c', $root . '/phpstan.neon.dist', $file], $root, timeout: 90);
    $status = $check->run();
    $report = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $messages = $report['files'][$file]['messages'] ?? [];
    if ($status !== 1 || count($messages) !== 1 || $messages[0]['identifier'] !== 'argument.type' || !str_contains($messages[0]['message'], 'Session')) {
        throw new RuntimeException('PHPStan must reject the session filter on panes: ' . $check->getOutput() . $check->getErrorOutput());
    }
    echo "PHPStan rejected the cross-model filter.\n";
} finally {
    if (is_file($file)) {
        unlink($file);
    }
    rmdir($directory);
}
