<?php

declare(strict_types=1);

use LibTmux\Format\Catalogue;
use LibTmux\Query\FilterCodec;

require dirname(__DIR__) . '/vendor/autoload.php';
$root = dirname(__DIR__);
$object = static fn(array $props): array => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
$definitions = $envelopes = [];
foreach (FilterCodec::TARGETS as $model => $target) {
    $ref = ['$ref' => '#/$defs/' . $target];
    $nodes = [$object(['op' => ['enum' => ['and', 'or']], 'args' => ['type' => 'array', 'items' => $ref, 'minItems' => 2, 'maxItems' => 128]]),
        $object(['op' => ['const' => 'not'], 'expr' => $ref])];
    foreach (FilterCodec::FIELDS[$model] as $field) {
        $kind = Catalogue::fields($model)[$field][1];
        $value = match ($kind) {
            'bool' => ['type' => 'boolean'],
            'uint' => ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]*)$'],
            'int' => ['type' => 'string', 'pattern' => '^(0|-?[1-9][0-9]*)$'],
            'pane-id' => ['type' => 'string', 'pattern' => '^%(0|[1-9][0-9]*)$'],
            'window-id' => ['type' => 'string', 'pattern' => '^@(0|[1-9][0-9]*)$'],
            'session-id' => ['type' => 'string', 'pattern' => '^\\$(0|[1-9][0-9]*)$'],
            default => ['type' => 'string'],
        };
        $ops = FilterCodec::wireOperators($kind);
        if ($field === 'pane_current_command') {
            $value['minLength'] = 1;
        }
        $nodes[] = $object(['op' => ['enum' => array_values(array_diff($ops, ['in']))], 'field' => ['const' => $field], 'value' => $value]);
        $nodes[] = $object(['op' => ['const' => 'in'], 'field' => ['const' => $field], 'value' => ['type' => 'array', 'items' => $value, 'maxItems' => 128]]);
    }
    $definitions[$target] = ['oneOf' => $nodes];
    $envelopes[] = $object(['version' => ['const' => 1], 'target' => ['const' => $target], 'expr' => $ref]);
}
$base = ['$schema' => 'https://json-schema.org/draft/2020-12/schema'];
$outputs = [
    'filter-rust-v1.schema.json' => $base + ['oneOf' => $envelopes, '$defs' => $definitions],
    'filter-ts-v1.schema.json' => $base + $object(['version' => ['const' => 1], 'model' => ['const' => 'pane'], 'where' => $object(['pane_active' => ['enum' => ['0', '1']]])]),
];
foreach ($outputs as $name => $schema) {
    $file = $root . '/docs/' . $name;
    $json = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (in_array('--check', $argv, true)) {
        if (!is_file($file) || file_get_contents($file) !== $json) {
            fwrite(STDERR, "Regenerate docs/$name.\n");
            exit(1);
        }
    } else {
        file_put_contents($file, $json);
    }
}
