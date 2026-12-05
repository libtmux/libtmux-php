<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

$options = getopt('', ['app:']);
$app = realpath($options['app'] ?? dirname(__DIR__));
$root = isset($options['app']) ? $app . '/vendor/libtmux/libtmux-php' : $app;
require getenv('LIBTMUX_CONTRIBUTOR_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
require_once $app . '/vendor/autoload.php';
$api = file_get_contents($root . '/docs/api.md');
$manifest = json_decode(file_get_contents($root . '/capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ([...$manifest['capabilities'], ...$manifest['workarounds']] as $claim) {
    $names = $claim['apis'];
    if (isset($claim['error'])) {
        $names[] = $claim['error'];
    }
    foreach ($names as $name) {
        $anchor = strtolower(str_replace(['\\', '::'], '-', $name));
        if (!str_contains($api, '<a id="' . $anchor . '"></a>')) {
            throw new RuntimeException("Missing API destination for $name in " . $claim['id']);
        }
        $parts = explode('::', $name);
        $reflection = new ReflectionClass($parts[0]);
        $file = $reflection->getFileName();
        if ($file === false || !str_starts_with($file, $root . '/src/')) {
            throw new RuntimeException("Capability $name loaded outside $root.");
        }
        if (isset($parts[1]) && !$reflection->getMethod($parts[1])->isPublic()) {
            throw new RuntimeException("Capability $name is private.");
        }
    }
}
function checkDocument(string $root, string $path, string $text): void
{
    static $contents = [];
    $text = preg_replace('/^```.*?^```[^\n]*$/ms', '', $text);
    preg_match_all('/\\]\\(([^)\\s]+)\\)/', $text, $markdown);
    $links = $markdown[1];
    preg_match_all('/\\b(href|src|srcset)="([^"]+)"/i', $text, $html, PREG_SET_ORDER);
    foreach ($html as [, $type, $value]) {
        if ($type === 'srcset') {
            foreach (explode(',', $value) as $candidate) {
                $links[] = preg_split('/\\s+/', trim($candidate))[0];
            }
        } else {
            $links[] = $value;
        }
    }
    foreach (array_unique($links) as $link) {
        if (str_starts_with($link, 'https://')) {
            continue;
        }
        [$file, $anchor] = array_pad(explode('#', $link, 2), 2, '');
        $target = realpath($file === '' ? $path : dirname($path) . '/' . rawurldecode($file));
        if ($target === false || !str_starts_with($target, realpath($root) . '/') || !is_file($target)) {
            throw new RuntimeException("Broken link $link in " . basename($path) . '.');
        }
        if ($anchor === '') {
            continue;
        }
        $source = $contents[$target] ??= file_get_contents($target);
        if (preg_match('/^L([1-9][0-9]*)$/D', $anchor, $line) && str_ends_with($target, '.php')) {
            if ((int) $line[1] <= substr_count($source, "\n") + (int) !str_ends_with($source, "\n")) {
                continue;
            }
        } elseif (str_contains($source, '<a id="' . $anchor . '">')) {
            continue;
        }
        throw new RuntimeException("Broken anchor $link in " . basename($path) . '.');
    }
}

foreach (['README.md', 'CHANGELOG.md', 'docs/api.md', 'docs/fields.md'] as $file) {
    checkDocument($root, $root . '/' . $file, file_get_contents($root . '/' . $file));
}
$readme = file_get_contents($root . '/README.md');
foreach (['src', 'srcset'] as $attribute) {
    $broken = preg_replace('/' . $attribute . '="assets\\/[^"]+"/', $attribute . '="assets/missing-image"', $readme, 1);
    try {
        checkDocument($root, $root . '/README.md', $broken);
    } catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), 'assets/missing-image')) {
            continue;
        }
        throw $error;
    }
    throw new RuntimeException("The $attribute control failed to detect a missing logo.");
}

$dir = sys_get_temp_dir() . '/libtmux-doc-check-' . bin2hex(random_bytes(8));
mkdir($dir, 0o700);
try {
    preg_match_all('/<!-- example [^>]+ -->.*?<!-- end example -->/s', $readme, $blocks);
    [$first, $second] = $blocks[0];
    $badHeading = 'example does not match its task heading';
    $selectionMarker = '/^<!-- example select-pane\.php -->\n(.*?)^<!-- end example -->$/ms';
    if (preg_match_all($selectionMarker, $readme, $matches, PREG_OFFSET_CAPTURE) !== 1) {
        throw new RuntimeException('Expected one marked select-pane.php example.');
    }
    [$selection, $start] = $matches[1][0];
    $exampleControls = [];
    foreach (['php' => "// Altered excerpt.\n", 'text' => "Unexpected output.\n"] as $language => $extra) {
        $fence = '/^```' . $language . '\n(.*?)^```$/ms';
        if (preg_match_all($fence, $selection, $fences, PREG_OFFSET_CAPTURE) !== 1) {
            throw new RuntimeException("Expected one $language fence in the select-pane.php example.");
        }
        [$body, $offset] = $fences[1][0];
        $changed = substr_replace($readme, $body . $extra, $start + $offset, strlen($body));
        if ($changed === $readme) {
            throw new RuntimeException("The select-pane.php $language control did not change its fence.");
        }
        $exampleControls[] = [$changed, 'excerpts or example output differ'];
    }
    foreach ([
        ...$exampleControls,
        [str_replace('examples/batch.php)', 'examples/missing.php)', $readme), 'missing examples/batch.php'],
        [strtr($readme, [$first => $second, $second => $first]), $badHeading],
        [str_replace($first, $first . "\n" . $first, $readme), $badHeading],
        [str_replace($first, '', $readme), $badHeading],
    ] as [$changed, $reason]) {
        file_put_contents($dir . '/README.md', $changed);
        $args = [PHP_BINARY, __DIR__ . '/examples.php'];
        if (isset($options['app'])) {
            $args[] = '--app=' . $app;
        }
        $args[] = $dir . '/README.md';
        $process = new Process($args, $app, timeout: 30);
        if ($process->run() === 0 || !str_contains($process->getErrorOutput() . $process->getOutput(), $reason)) {
            throw new RuntimeException("Documentation negative control failed for $reason.");
        }
    }
} finally {
    @unlink($dir . '/README.md');
    rmdir($dir);
}
echo "Capability links, installed documentation destinations and README controls passed.\n";
