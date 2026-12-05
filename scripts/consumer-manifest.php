<?php

declare(strict_types=1);

[, $manifest, $app, $artifact, $revision] = $argv;
$package = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$package['version'] = 'dev-master';
$package['dist'] = [
    'type' => pathinfo($artifact, PATHINFO_EXTENSION),
    'url' => 'file://' . $artifact,
    'reference' => $revision,
];
$requires = [$package['name'] => $package['version']];
$process = getenv('LIBTMUX_CONSUMER_PROCESS');
if ($process !== false && $process !== '') {
    $requires['symfony/process'] = $process;
}
$consumer = [
    'name' => 'libtmux-tests/installed-consumer',
    'require' => $requires,
    'repositories' => [['type' => 'package', 'package' => $package]],
];
file_put_contents($app . '/composer.json', json_encode($consumer, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
