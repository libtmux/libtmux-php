<?php

declare(strict_types=1);

use LibTmux\Exception\UnrepresentableFilter;
use LibTmux\Format\Catalogue;
use LibTmux\Model\PaneId;
use LibTmux\Model\PlacementKind;
use LibTmux\Model\SessionId;
use LibTmux\Model\WindowId;
use LibTmux\Query\Filter;
use LibTmux\Query\FilterCodec;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\WireProfile;

require dirname(__DIR__) . '/vendor/autoload.php';

/** Exercise the descriptor's predicates and round-trip each accepted wire document. */
function fieldOperations(object $descriptor, mixed $sample): string
{
    $columns = ['local' => []];
    foreach (WireProfile::cases() as $profile) {
        $columns[$profile->value] = [];
    }
    foreach ((new ReflectionClass($descriptor))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ((string) $method->getReturnType() !== Filter::class) {
            continue;
        }
        $args = match ($method->name) {
            'matches' => [new PcrePattern('/pane/')],
            'between' => [2, 4],
            'isNull' => [],
            default => [$sample],
        };
        $filter = $method->invoke($descriptor, ...$args);
        $label = '`' . $method->name . '()`';
        $columns['local'][] = $label;
        foreach (WireProfile::cases() as $profile) {
            try {
                $json = FilterCodec::encode($filter, $profile);
            } catch (UnrepresentableFilter) {
                continue;
            }
            $decoded = FilterCodec::decode($filter->model, $json, $profile);
            if (FilterCodec::encode($decoded, $profile) !== $json) {
                throw new RuntimeException("{$profile->name} changed the saved {$method->name}() filter.");
            }
            $columns[$profile->value][] = $label;
        }
    }

    return implode(' | ', array_map(static fn(array $names): string => $names === [] ? '—' : implode(', ', $names), $columns));
}

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$outputs = [];
$reference = <<<'MARKDOWN'
    # Observation fields

    Choose a field on the model you select. The native projection column gives the tmux format read by a snapshot. PHP computes derived values and relations. Each row lists the methods available locally and those accepted by each saved-filter profile.

    Apply a local predicate with [`Selection::matching()`](api.md#libtmux-query-selection-matching). Text fields support `startsWith()` and `matches(PcrePattern)` locally. Saving either predicate in either profile throws [`UnrepresentableFilter`](api.md#libtmux-exception-unrepresentablefilter). For supported integer fields, Rust V1 encodes `between(2, 4)` as an inclusive `gte` and `lte` joined with `and`.

    Save `PaneFields::active()->eq(true)` to exchange pane activity in either profile. Pass the same profile to [`FilterCodec::encode()`](api.md#libtmux-query-filtercodec-encode) and [`FilterCodec::decode()`](api.md#libtmux-query-filtercodec-decode). The [filter exchange example](../examples/filter-exchange.php) reloads both documents and selects the active pane on a private server.

    Validate a saved filter with its [Rust V1 schema](filter-rust-v1.schema.json) or [TypeScript V1 schema](filter-ts-v1.schema.json).

    MARKDOWN;
$short = static fn(string $class): string => substr($class, (int) strrpos($class, '\\') + 1);
$nounFor = static fn(string $name): string => $name === 'WindowLink' ? 'window link' : strtolower($name);
foreach (Catalogue::FIELDS as $model => $native) {
    $name = $short($model);
    $noun = $nounFor($name);
    $imports = [$model => true];
    $methods = [];
    $reference .= "\n## $name\n\n| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |\n|---|---|---|---|---|---|---|\n";
    foreach ($native + (Catalogue::DERIVED[$model] ?? []) as $token => $definition) {
        [$method, $kind] = $definition;
        $descriptor = match ($kind) {
            'text' => 'TextField',
            'int', 'uint' => 'IntField',
            'bool' => 'BoolField',
            'nullable-uint' => 'OptionalIntField',
            'nullable-session-id' => 'OptionalIdField',
            'placement' => 'PlacementField',
            default => 'IdField',
        };
        $args = "$name::class, '$token'";
        $generics = $name;
        if (str_ends_with($kind, '-id')) {
            $id = ucfirst(str_replace(['nullable-', '-id'], '', $kind)) . 'Id';
            $imports['LibTmux\\Model\\' . $id] = true;
            $args .= ", $id::class";
            $generics .= ", $id";
        }
        $return = $kind === 'placement' ? $descriptor : "$descriptor<$generics>";
        $text = isset($native[$token])
            ? "Compare the tmux format `$token`" . (str_starts_with($kind, 'nullable-') ? ', which can be empty.' : '.')
            : "Compare `$token`, which the library derives from other tmux formats.";
        $text .= isset($definition[2]) ? " The library reads it on tmux $definition[2] and later." : '';
        $methods[] = "    /**\n     * $text\n     *\n     * @return $return\n     */\n    public static function $method(): $descriptor\n    {\n        return new $descriptor($args);\n    }";
        $fieldClass = 'LibTmux\\Query\\' . $descriptor;
        $sample = match ($kind) {
            'pane-id' => new PaneId('%1'),
            'window-id' => new WindowId('@1'),
            'nullable-session-id', 'session-id' => new SessionId('$1'),
            'text' => 'pane',
            'bool' => true,
            'int', 'uint', 'nullable-uint' => 2,
            'placement' => PlacementKind::Tiled,
        };
        $field = str_ends_with($kind, '-id') ? new $fieldClass($model, $token, $sample::class) : new $fieldClass($model, $token);
        $listed = fieldOperations($field, $sample);
        $available = $definition[2] ?? '3.3a';
        $source = isset($native[$token]) ? "`$token`" : 'derived';
        $anchor = 'field-' . strtolower($name) . '-' . strtolower($method);
        $api = 'libtmux-query-' . strtolower($name) . 'fields-' . strtolower($method);
        $reference .= "| <a id=\"$anchor\"></a>[`$method()`](api.md#$api) | $source | $kind | $available | $listed |\n";
    }
    foreach (Catalogue::RELATIONS[$model] as $method => [$kind, $child]) {
        $descriptor = $kind === 'one' ? 'OneField' : 'ManyField';
        $imports[$child] = true;
        $childName = $short($child);
        $childNoun = $nounFor($childName);
        $related = $kind === 'one' ? $childNoun : $childNoun . 's';
        $text = "Test the $noun's $related with a filter for {$childNoun}s.";
        $methods[] = "    /**\n     * $text\n     *\n     * @return $descriptor<$name, $childName>\n     */\n    public static function $method(): $descriptor\n    {\n        return new $descriptor($name::class, '$method', $childName::class);\n    }";
        $fieldClass = 'LibTmux\\Query\\' . $descriptor;
        $listed = fieldOperations(new $fieldClass($model, $method, $child), Filter::allOf($child));
        $anchor = 'field-' . strtolower($name) . '-' . strtolower($method);
        $api = 'libtmux-query-' . strtolower($name) . 'fields-' . strtolower($method);
        $reference .= "| <a id=\"$anchor\"></a>[`$method()`](api.md#$api) | local relation | $childName | 3.3a | $listed |\n";
    }
    ksort($imports);
    $uses = implode("\n", array_map(static fn(string $class): string => "use $class;", array_keys($imports)));
    $body = implode("\n\n", $methods);
    $outputs["src/Query/{$name}Fields.php"] = "<?php\n\ndeclare(strict_types=1);\n\nnamespace LibTmux\\Query;\n\n$uses\n\n// Generated by scripts/generate-fields.php.\n/** The fields of a $noun that a filter can compare. */\nfinal class {$name}Fields\n{\n$body\n}\n";
}
$outputs['docs/fields.md'] = $reference;

$drift = false;
foreach ($outputs as $relative => $content) {
    $path = $root . '/' . $relative;
    if (is_file($path) && file_get_contents($path) === $content) {
        continue;
    }
    if ($check) {
        fwrite(STDERR, "Generated field reference differs: $relative\n");
        $drift = true;
    } else {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }
        file_put_contents($path, $content);
    }
}
exit($drift ? 1 : 0);
