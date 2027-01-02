<?php

declare(strict_types=1);

use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Tests\Support\TmuxFixture;
use Symfony\Component\Process\Process;

$options = getopt('', ['write', 'app:'], $position);
$write = isset($options['write']);
$source = dirname(__DIR__);
$app = realpath($options['app'] ?? (is_file($source . '/vendor/autoload.php') ? $source : dirname($source, 3)));
if ($app === false || !is_file($app . '/vendor/autoload.php')) {
    throw new RuntimeException('Install the application with Composer before running its examples.');
}
$root = isset($options['app']) ? $app . '/vendor/libtmux/libtmux-php' : $source;
$autoload = $app . '/vendor/autoload.php';
require getenv('LIBTMUX_CONTRIBUTOR_AUTOLOAD') ?: $source . '/vendor/autoload.php';
require_once $source . '/tests/Support/TmuxFixture.php';
TmuxFixture::prepareExampleEnvironment();

$readmePath = $argv[$position] ?? $root . '/README.md';
$readme = file_get_contents($readmePath);
$recipes = json_decode(file_get_contents($root . '/examples/recipes.json'), true, flags: JSON_THROW_ON_ERROR);
$files = array_map(basename(...), glob($root . '/examples/*.php'));
$files = array_values(array_diff($files, ['bootstrap.php']));
$names = array_keys($recipes);
sort($files);
sort($names);
if ($names !== $files) {
    throw new RuntimeException('Every executable example needs an expected output.');
}

function expectedObserverRefusal(string $app): ?string
{
    $installed = json_decode(file_get_contents($app . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
    $revolt = array_find($installed['packages'], static fn(array $package): bool => $package['name'] === 'revolt/event-loop');
    if (!str_starts_with($revolt['version_normalized'] ?? '', '1.')) {
        return 'Install revolt/event-loop ^1 to use RevoltRunner.';
    }
    $release = selectedRelease();
    return in_array($release, ['3.7', '3.7a', '3.8'], true) ? null
        : "Pane output requires a qualified matching tmux client and daemon. Found client $release and daemon $release.";
}

function selectedRelease(): string
{
    $version = (new Process(['tmux', '-V']))->mustRun()->getOutput();
    if (preg_match('/\\Atmux ([^\\s]+)\\n\\z/', $version, $match) !== 1) {
        throw new RuntimeException('Cannot identify the tmux release selected for the recipes.');
    }
    return $match[1];
}

/** The manifest gives the release from which a program run is offered. An installed application has no contributor classes. */
function expectedProgramRefusal(string $root): ?string
{
    $manifest = json_decode(file_get_contents($root . '/capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
    $claim = array_find($manifest['capabilities'], static fn(array $claim): bool => $claim['id'] === 'program-owned');
    $parts = static function (string $release): array {
        if (preg_match('/\\A([0-9]+)\\.([0-9]+)([a-z]?)\\z/', $release, $match) !== 1) {
            throw new RuntimeException("Cannot compare the tmux release $release.");
        }
        return [(int) $match[1], (int) $match[2], $match[3]];
    };
    $release = selectedRelease();
    return $parts($release) >= $parts($claim['since']) ? null : "tmux $release does not support program-owned.";
}

function checkProgram(array $command, string $cwd, string $expected, string $name, ?string $refusal = null): void
{
    $process = new Process($command, $cwd, timeout: 12);
    if ($refusal !== null) {
        $exit = $process->run();
        if ($exit !== 78 || $process->getOutput() !== ''
            || $process->getErrorOutput() !== UnsupportedFeature::class . ": $refusal\n") {
            throw new RuntimeException("Expected an explicit refusal from $name. Exit $exit.\n" . $process->getOutput() . $process->getErrorOutput());
        }
        return;
    }
    $process->mustRun();
    if ($process->getOutput() !== $expected || $process->getErrorOutput() !== '') {
        throw new RuntimeException("Unexpected output from $name:\n" . $process->getOutput() . $process->getErrorOutput());
    }
}

$headings = [
    'libtmux-server-createprivate' => 'quickstart.php',
    'libtmux-query-selection-one' => 'select-pane.php',
    'libtmux-panetarget-splithorizontal' => 'split-and-capture.php',
];
$marker = '/<!-- example ([a-z0-9-]+\.php) -->.*?<!-- end example -->/s';
$sections = preg_split('/(?=^## )/m', $readme);
$pasted = [];
$ticks = str_repeat(chr(96), 3);
foreach ($sections as &$section) {
    preg_match('/^## \[[^\]\n]+\]\(docs\/api\.md#([\w-]+)\)/', $section, $heading);
    $expected = $headings[$heading[1] ?? ''] ?? null;
    $count = preg_match_all($marker, $section, $markers);
    if ($expected === null && $count === 0) {
        continue;
    }
    if ($expected === null || $count !== 1 || $markers[1][0] !== $expected || isset($pasted[$expected])) {
        throw new RuntimeException('README example does not match its task heading.');
    }
    $source = file_get_contents($root . '/examples/' . $expected);
    $snippet = str_replace("require __DIR__ . '/bootstrap.php';", "require __DIR__ . '/vendor/autoload.php';", $source, $replaced);
    if ($replaced !== 1) {
        throw new RuntimeException("Missing example bootstrap in $expected.");
    }
    $block = "<!-- example $expected -->\n{$ticks}php\n" . rtrim($snippet)
        . "\n$ticks\n\n{$ticks}text\n" . $recipes[$expected] . "$ticks\n<!-- end example -->";
    $section = str_replace($markers[0][0], $block, $section);
    $pasted[$expected] = $snippet;
}
unset($section);
if (array_diff($headings, array_keys($pasted))) {
    throw new RuntimeException('README is missing a required task example.');
}
$rendered = implode('', $sections);
if ($rendered !== $readme && !$write) {
    throw new RuntimeException('README excerpts or example output differ from their executable files.');
}
foreach ($recipes as $name => $expected) {
    if (!str_contains($rendered, 'examples/' . $name . ')')) {
        throw new RuntimeException("README is missing examples/$name.");
    }
    checkProgram(
        [PHP_BINARY, '-d', "auto_prepend_file=$autoload", $root . '/examples/' . $name],
        $app,
        $expected,
        $name,
        match ($name) {
            'watch-output.php' => expectedObserverRefusal($app),
            'retained-program.php' => expectedProgramRefusal($root),
            default => null,
        },
    );
}
if (isset($options['app'])) {
    checkProgram(
        [PHP_BINARY, '-n', '-d', 'disable_functions=ctype_digit,filter_var', $root . '/examples/retained-program.php'],
        $app,
        $recipes['retained-program.php'],
        'retained program on minimal PHP',
        expectedProgramRefusal($root),
    );
}
$file = tempnam($app, '.libtmux-example-');
try {
    foreach ($pasted as $name => $snippet) {
        file_put_contents($file, $snippet);
        checkProgram([PHP_BINARY, $file], $app, $recipes[$name], "README $name");
    }
} finally {
    unlink($file);
}
if ($write && $rendered !== $readme) {
    file_put_contents($readmePath, $rendered);
}
echo count($recipes), ' executable examples and ', count($pasted), " README programs passed.\n";
