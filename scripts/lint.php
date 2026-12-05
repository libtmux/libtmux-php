<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$files = [$root . '/.php-cs-fixer.dist.php'];
foreach (['src', 'tests', 'examples', 'scripts'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
$lint = new Process([PHP_BINARY, '-l', ...$files]);
$lint->run();
if (!$lint->isSuccessful()) {
    fwrite(STDERR, $lint->getOutput() . $lint->getErrorOutput());
    exit(1);
}
printf("Checked the syntax of %d PHP files.\n", count($files));
