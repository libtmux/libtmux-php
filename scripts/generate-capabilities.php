<?php

declare(strict_types=1);

use LibTmux\Support\Capabilities;
use LibTmux\Support\TmuxVersion;

require dirname(__DIR__) . '/vendor/autoload.php';

$entries = static function (array $rules): array {
    $rows = [];
    foreach ($rules as $id => $rule) {
        $rows[] = ['id' => $id] + $rule;
    }

    return $rows;
};
$manifest = [
    'schema' => 'libtmux-capabilities/1', 'port' => 'php', 'floor' => ['minimum' => TmuxVersion::MINIMUM],
    'capabilities' => $entries(Capabilities::FEATURES), 'workarounds' => $entries(Capabilities::WORKAROUNDS),
];
$bytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
$file = dirname(__DIR__) . '/capabilities.json';
if (in_array('--check', $argv, true)) {
    if (!is_file($file) || file_get_contents($file) !== $bytes) {
        fwrite(STDERR, "capabilities.json differs from the command guards.\n");
        exit(1);
    }
} else {
    file_put_contents($file, $bytes);
}
