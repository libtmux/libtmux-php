<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

if (!class_exists(ClassLoader::class, false)) {
    $development = dirname(__DIR__) . '/vendor/autoload.php';
    require is_file($development) ? $development : dirname(__DIR__, 3) . '/autoload.php';
}
