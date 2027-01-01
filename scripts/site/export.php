<?php

declare(strict_types=1);

use LibTmux\Format\Catalogue;
use LibTmux\Support\Capabilities;

const PACKAGE = 'libtmux/libtmux-php';
const EXPORTER = 'scripts/site/export.php';
const PACKAGE_SOURCE_URL = 'https://github.com/' . PACKAGE . '/blob/master/';
const PACKAGE_SOURCE_DOCUMENTS = [
    'capabilities.json',
    'docs/filter-rust-v1.schema.json',
    'docs/filter-ts-v1.schema.json',
];
const TYPE_TAGS = [
    '@extends' => 'Extends',
    '@implements' => 'Implements',
    '@template' => 'Type parameter:',
    '@var' => 'Type:',
];

$root = dirname(__DIR__, 2);
chdir($root);
spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'LibTmux\\')) {
        require 'src/' . str_replace('\\', '/', substr($name, 8)) . '.php';
    }
});

/** Run Git without a shell. Keep stderr attached so a failed lookup explains itself. */
function gitOutput(string ...$arguments): string
{
    $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run Git.');
    }
    $value = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $value === false) {
        throw new RuntimeException('Git failed for ' . implode(' ', $arguments));
    }

    return rtrim($value, "\r\n");
}

function anchor(string $id): string
{
    return trim(strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', str_replace('::$', '::property-', $id))), '-');
}

/** Index exact headers and parameter spellings, including promoted properties and nested defaults. */
function declarations(string $source): array
{
    $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
    $entries = [];
    $depth = 0;
    $imports = [];
    for ($i = 0; $i < count($tokens); ++$i) {
        $token = $tokens[$i];
        if ($depth === 0 && $token->id === T_USE) {
            $use = '';
            for ($j = $i + 1; $tokens[$j]->text !== ';'; ++$j) {
                $use .= $tokens[$j]->text;
            }
            $use = trim($use);
            if (preg_match('/^(?:function|const)\s/i', $use)) {
                continue;
            }
            $prefix = '';
            if (preg_match('/^(.*?)\s*\{(.+)\}$/s', $use, $group)) {
                $prefix = trim($group[1]);
                $use = $group[2];
            }
            foreach (explode(',', $use) as $item) {
                $parts = preg_split('/\s+as\s+/i', trim($item));
                if ($parts[0] === '' || preg_match('/^(?:function|const)\s/i', $parts[0])) {
                    continue;
                }
                $qualified = ltrim($prefix . $parts[0], '\\');
                $name = explode('\\', $qualified);
                $imports[$parts[1] ?? end($name)] = $qualified;
            }
        }
        if ($token->text === '{' || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            ++$depth;
            continue;
        }
        if ($token->text === '}') {
            --$depth;
            continue;
        }
        $type = $depth === 0 && in_array($token->id, [T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE], true);
        $method = $depth === 1 && $token->id === T_FUNCTION;
        $constant = $depth === 1 && in_array($token->id, [T_CASE, T_CONST], true);
        $property = $depth === 1 && $token->id === T_VARIABLE;
        if (!$type && !$method && !$constant && !$property) {
            continue;
        }

        $start = $i;
        while ($start > 0 && !in_array($tokens[$start - 1]->text, [';', '{', '}', '(', ','], true)
            && !$tokens[$start - 1]->is([T_DOC_COMMENT, T_COMMENT, T_OPEN_TAG])) {
            --$start;
        }
        $header = '';
        $params = [];
        $argument = '';
        $paramName = null;
        $nest = 0;
        $name = $property ? $token->text : null;
        for ($j = $start; isset($tokens[$j]); ++$j) {
            $t = $tokens[$j];
            if ($t->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }
            if ($nest === 0 && in_array($t->text, ['{', ';'], true)) {
                break;
            }
            if ($j > $i && $t->id === T_STRING && $nest === 0 && ($name === null || ($constant && !str_contains($header, '=')))) {
                $name = $t->text;
            }
            if ($method && $nest === 1 && $t->id === T_VARIABLE && $paramName === null) {
                $paramName = $t->text;
                $paramLine = $t->line;
            }
            if ($method && $nest === 1 && in_array($t->text, [',', ')'], true)) {
                if ($paramName !== null) {
                    $params[substr($paramName, 1)] = ['raw' => trim($argument), 'line' => $paramLine];
                }
                $paramName = null;
                $argument = '';
            } elseif ($method && $nest > 0) {
                $argument .= $t->text;
            }
            $header .= $t->text;
            if (in_array($t->text, ['(', '['], true)) {
                ++$nest;
            } elseif (in_array($t->text, [')', ']'], true)) {
                --$nest;
            }
        }
        if ($name === null) {
            throw new RuntimeException("Missing declaration name on line {$token->line}");
        }
        $key = $method ? 'method:' . $name : ($type ? 'type' : $name);
        $entries[$key] = ['raw' => trim($header), 'line' => $token->line, 'parameters' => $params];
        // A constructor parameter is also a property when its visibility is explicit.
        if ($method) {
            foreach ($params as $p => $param) {
                if (preg_match('/^(?:public|protected|private)\s/', $param['raw'])) {
                    $entries['$' . $p] = $param + ['parameters' => []];
                }
            }
        }
        // Skip the remaining tokens in the header so parameters cannot be mistaken for properties.
        $i = $j - 1;
    }

    return [$entries, $imports];
}

/** A trait's imports are lexical, while self names its consuming public class. */
function qualifiedClass(string $class, array $owner): string|false
{
    $context = $owner['parent'] ?? $owner['id'];
    $namespace = $owner['declaringNamespace'] ?? $owner['namespace'];
    if ($class === 'self' || $class === 'static' || $class === '') {
        $type = $context;
    } elseif ($class === 'parent') {
        $type = get_parent_class($context);
    } elseif (str_starts_with($class, '\\')) {
        $type = substr($class, 1);
    } elseif (str_starts_with($class, 'namespace\\')) {
        $type = $namespace . '\\' . substr($class, 10);
    } else {
        [$short, $rest] = array_pad(explode('\\', $class, 2), 2, null);
        $type = ($owner['imports'][$short] ?? $namespace . '\\' . $short) . ($rest === null ? '' : '\\' . $rest);
    }
    return $type;
}

function resolveSymbol(string $name, array $owner, array $symbols): ?string
{
    [$class, $member] = array_pad(explode('::', preg_replace('/\(\)$/', '', $name), 2), 2, null);
    $type = qualifiedClass($class, $owner);
    if (!$type) {
        return null;
    }
    $id = $member === null ? $type : $type . '::' . $member;
    if (isset($symbols[$id])) {
        return $id;
    }
    // Inherited methods keep one public page at the declaration that supplies the contract.
    if ($member !== null && isset($symbols[$type]) && method_exists($type, $member)) {
        $method = new ReflectionMethod($type, $member);
        $id = $method->getDeclaringClass()->name . '::' . $method->name;
        return isset($symbols[$id]) ? $id : null;
    }
    return null;
}

/** Split a docblock into its description and tags. A tag keeps the lines that continue it. */
function docBlocks(string $raw): array
{
    return preg_split('/\n(?=@[\w-]+\b)/', trim(preg_replace('/^[ \t]*\* ?/m', '', substr($raw, 3, -2))));
}

/** Read the type and the description that a method's docblock gives one parameter. */
function parameterTag(string $raw, string $name): ?array
{
    foreach (docBlocks($raw) as $block) {
        if (preg_match('/^@param\s+([^$]+?)\s+(?:\.{3})?\$' . preg_quote($name, '/') . '\b(.*)$/s', $block, $match)) {
            return preg_replace('/\s*\n\s*/', ' ', [$match[1], trim($match[2])]);
        }
    }

    return null;
}

/** Keep PHPDoc prose and source annotations available to regular Markdown and libtmux.org. */
function documentSymbol(array &$symbol, callable $resolve, array &$references, array $recipes): string
{
    $blocks = docBlocks($symbol['nativeDocumentation'][0]);
    $description = str_starts_with($blocks[0], '@') ? '' : trim(array_shift($blocks));
    $package = $site = [];
    $annotations = $siteAnnotations = [];
    $doc = ['summary' => ''];
    $signature = &$symbol['signatures'][0];
    $link = static function (string $name, bool $installed, ?string $label = null) use ($resolve, $symbol, &$references): string {
        if (preg_match('~^https://libtmux\.org/tmux/latest/manual/([a-z][a-z0-9-]+)/$~D', $name, $match)) {
            return $installed ? '[`' . $match[1] . '`](' . $name . ')' : '`' . $match[1] . '`';
        }
        if (str_starts_with($name, PACKAGE_SOURCE_URL)) {
            $file = substr($name, strlen(PACKAGE_SOURCE_URL));
            if (in_array($file, PACKAGE_SOURCE_DOCUMENTS, true)) {
                return '[' . ($label ?: '`' . basename($file) . '`') . '](' . ($installed ? "../$file" : $name) . ')';
            }
        }
        if (str_starts_with($name, 'https://')) {
            return '[' . ($label ?: $name) . '](' . $name . ')';
        }
        $target = $resolve($name) ?? throw new RuntimeException("Unknown PHPDoc target $name on {$symbol['id']} in {$symbol['source']['file']}.");
        $references[$target] ??= ['target' => $target, 'kind' => 'see'];
        $spelling = $label ?: '`' . $name . '`';
        if ($installed) {
            return '[' . $spelling . '](#' . anchor($target) . ')';
        }
        return ($label ? $label . ' (' : '') . '`' . $target . '`' . ($label ? ')' : '');
    };
    $inline = static fn(string $text, bool $installed): string => preg_replace_callback(
        '/\{@(?:link|see)\s+([^\s}]+)(?:\s+([^}]+))?}/',
        static fn(array $hit): string => $link($hit[1], $installed, $hit[2] ?? null),
        $text,
    );
    foreach ($signature['params'] as &$param) {
        if (isset($param['doc'])) {
            $param['doc'] = $inline($param['doc'], false);
        }
    }
    unset($param);
    if ($description !== '') {
        [$summary, $body] = array_pad(preg_split('/\n\s*\n/', $description, 2), 2, '');
        $doc['summary'] = $inline($summary, false);
        if ($body !== '') {
            $site[] = $inline($body, false);
        }
        $package[] = $inline($description, true);
    }
    foreach ($blocks as $block) {
        [$tag, $value] = array_pad(preg_split('/\s+/', trim($block), 2), 2, '');
        [$name, $text] = array_pad(preg_split('/\s+/', $value, 2), 2, '');
        switch ($tag) {
            case '@example':
                // A relative PHPDoc example is resolved from the declaring file or the package examples directory.
                $base = dirname($symbol['source']['file']);
                $path = realpath("$base/$name") ?: realpath("examples/$name");
                $root = realpath('examples') . DIRECTORY_SEPARATOR;
                if ($path === false || !str_starts_with($path, $root) || !isset($recipes[substr($path, strlen($root))])) {
                    throw new RuntimeException("Unknown PHPDoc example $name on {$symbol['id']}.");
                }
                $file = 'examples/' . substr($path, strlen($root));
                $package[] = 'Example [' . ($text ?: '`' . $file . '`') . '](../' . $file . ').';
                // A reader saves the program in an application, where Composer's autoloader is.
                $code = str_replace("require __DIR__ . '/bootstrap.php';", "require __DIR__ . '/vendor/autoload.php';", file_get_contents($path));
                $doc['examples'][] = ['lang' => 'php', 'code' => $code, 'intro' => $text ?: $file,
                    'sourceUrl' => $file];
                break;
            case '@see':
                $package[] = 'See ' . $link($name, true) . ($text === '' ? '.' : ' ' . $inline($text, true));
                $site[] = 'See ' . $link($name, false) . ($text === '' ? '.' : ' ' . $inline($text, false));
                break;
            case '@throws':
                $target = $resolve($name);
                $type = $target ?? qualifiedClass($name, $symbol);
                if (!$type || !class_exists($type, false) || !is_a($type, Throwable::class, true)) {
                    throw new RuntimeException("Invalid PHPDoc exception $name on {$symbol['id']}.");
                }
                if ($target === null && !(new ReflectionClass($type))->isInternal()) {
                    throw new RuntimeException("Unknown public PHPDoc exception $name on {$symbol['id']}.");
                }
                $signature['raises'][] = ['type' => $type, 'doc' => $inline($text, false)];
                $destination = $target === null ? '[`' . $type . '`](https://www.php.net/class.' . strtolower($type) . ')' : $link($name, true);
                $package[] = 'Throws ' . $destination . '.' . ($text === '' ? '' : ' ' . $inline($text, true));
                break;
            case '@deprecated':
                $doc['deprecated'] = $inline($value, false);
                $package[] = 'Deprecated. ' . $inline($value, true);
                break;
            default:
                $annotations[] = trim($block);
                if ($tag === '@return') {
                    $signature['returnsDoc'] = '`' . $value . '`';
                } elseif (isset(TYPE_TAGS[$tag])) {
                    $site[] = TYPE_TAGS[$tag] . ' `' . $value . '`.';
                } elseif (!in_array($tag, ['@param', '@phpstan-impure', '@phpstan-type'], true)) {
                    // The site shows parameter and return types beside the signature.
                    $siteAnnotations[] = trim($block);
                }
        }
    }
    $fence = static fn(array $lines): string => "```php\n/**\n * " . str_replace("\n", "\n * ", implode("\n", $lines)) . "\n */\n```";
    if ($annotations !== []) {
        $package[] = $fence($annotations);
    }
    if ($siteAnnotations !== []) {
        $site[] = $fence($siteAnnotations);
    }
    if ($site !== []) {
        $doc['body'] = implode("\n\n", $site);
    }
    $symbol['doc'] = $doc;

    return implode("\n\n", $package);
}

function publicSymbols(string $root, array $sources): array
{
    $indexes = [];
    $types = [];
    foreach ($sources as $file => $source) {
        if (!str_starts_with($file, 'src/') || !str_ends_with($file, '.php')) {
            continue;
        }
        $class = 'LibTmux\\' . str_replace('/', '\\', substr($file, 4, -4));
        $types[$class] = new ReflectionClass($class);
        $indexes[$file] = declarations($source);
    }
    $result = [];
    foreach ($types as $class => $type) {
        if (str_contains($type->getDocComment() ?: '', '@internal')) {
            continue;
        }
        $file = substr($type->getFileName(), strlen($root) + 1);
        $kind = match (true) {
            $type->isEnum() => 'enum',
            $type->isInterface() => 'interface',
            $type->isTrait() => 'trait',
            $type->isSubclassOf(Throwable::class) => 'exception',
            default => 'class',
        };
        $members = [[$class, $type, $kind, $file, 'type']];
        // Preserve existing member links when a deprecated class inherits its replacement's implementation.
        $legacy = str_contains($type->getDocComment() ?: '', '@deprecated');
        foreach ($type->getMethods(ReflectionMethod::IS_PUBLIC) as $member) {
            $declaring = $member->getDeclaringClass()->name;
            if ($member->getFileName() && ($declaring === $class || ($legacy && isset($types[$declaring])))) {
                $path = substr($member->getFileName(), strlen($root) + 1);
                $members[] = [$class . '::' . $member->name, $member, 'method', $path, 'method:' . $member->name];
            }
        }
        foreach ($type->getProperties(ReflectionProperty::IS_PUBLIC) as $member) {
            if ($member->getDeclaringClass()->name === $class && !($type->isEnum() && in_array($member->name, ['name', 'value'], true))) {
                $members[] = [$class . '::$' . $member->name, $member, 'property', $file, '$' . $member->name];
            }
        }
        foreach ($type->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $member) {
            if ($member->getDeclaringClass()->name === $class) {
                $members[] = [$class . '::' . $member->name, $member, 'constant', $file, $member->name];
            }
        }

        foreach ($members as [$id, $member, $kind, $file, $key]) {
            $doc = $member->getDocComment() ?: '';
            if (str_contains($doc, '@internal')) {
                continue;
            }
            if ($doc === '' && $member instanceof ReflectionProperty && $member->isPromoted()) {
                // Without a docblock of its own, a promoted property is described by its constructor parameter.
                $text = parameterTag($type->getConstructor()->getDocComment() ?: '', $member->name)[1] ?? '';
                $doc = $text === '' ? '' : "/** $text */";
            }
            [$entries, $imports] = $indexes[$file];
            $declaration = $entries[$key] ?? throw new RuntimeException("Cannot locate $file $key.");
            $raw = $declaration['raw'];
            $signature = ['raw' => $raw, 'params' => []];
            if ($member instanceof ReflectionMethod) {
                foreach ($member->getParameters() as $p) {
                    $spelling = $declaration['parameters'][$p->name]['raw'];
                    [$before, $after] = explode('$' . $p->name, $spelling, 2);
                    $pType = trim(preg_replace('/\b(public|protected|private|readonly)\s+|[&.]+$/', '', trim($before)));
                    $param = ['name' => $p->name];
                    if ($pType !== '') {
                        $param['type'] = $pType;
                    }
                    if ($p->isVariadic()) {
                        $param['variadic'] = 'positional';
                    }
                    if (str_starts_with(ltrim($after), '=')) {
                        $param['default'] = ltrim(substr(ltrim($after), 1));
                    }
                    $tag = parameterTag($doc, $p->name);
                    if ($tag !== null) {
                        // The site shows the declared type beside the name.
                        $param['doc'] = trim(($tag[0] === $pType ? '' : '`' . $tag[0] . '` ') . $tag[1]);
                    }
                    $signature['params'][] = $param;
                }
                if ($member->hasReturnType() && preg_match('/\)\s*:\s*([^()]+)$/', $raw, $returns)) {
                    $signature['returns'] = trim($returns[1]);
                }
            }
            $name = $member instanceof ReflectionClass ? $member->getShortName() : $member->name;
            $symbol = ['id' => $id, 'publicId' => $id, 'name' => $name, 'kind' => $kind, 'modifiers' => [],
                'signatures' => [$signature], 'source' => ['file' => $file, 'line' => $declaration['line']],
                'namespace' => $type->getNamespaceName(), 'imports' => $imports,
                'anchor' => anchor($id), 'package' => PACKAGE, 'product' => 'core'];
            $lexical = 'LibTmux\\' . str_replace('/', '\\', substr($file, 4, -4));
            if ($types[$lexical]->getNamespaceName() !== $symbol['namespace']) {
                $symbol['declaringNamespace'] = $types[$lexical]->getNamespaceName();
            }
            if ($member instanceof ReflectionClass) {
                $bases = $member->getInterfaceNames();
                if ($member->getParentClass()) {
                    array_unshift($bases, $member->getParentClass()->name);
                }
                if ($bases !== []) {
                    $symbol['extends'] = $bases;
                }
            } else {
                $symbol['parent'] = $class;
            }
            foreach (['static' => 'isStatic', 'abstract' => 'isAbstract', 'readonly' => 'isReadOnly'] as $modifier => $check) {
                if (method_exists($member, $check) && $member->$check()) {
                    $symbol['modifiers'][] = $modifier;
                }
            }
            if ($doc !== '') {
                $symbol['nativeDocumentation'] = [$doc];
            } elseif ($member instanceof ReflectionMethod && $member->hasPrototype()) {
                $prototype = $member->getPrototype();
                $symbol['documentedBy'] = $prototype->getDeclaringClass()->name . '::' . $prototype->name;
            }
            $result[$id] = $symbol;
        }
    }
    ksort($result, SORT_STRING);
    $anchors = [];
    $recipes = json_decode(file_get_contents('examples/recipes.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($result as $id => &$symbol) {
        if (isset($anchors[$symbol['anchor']])) {
            throw new RuntimeException("Duplicate anchor for $id.");
        }
        $anchors[$symbol['anchor']] = true;
        $references = [];
        $resolve = static fn(string $name): ?string => resolveSymbol($name, $symbol, $result);
        $typeLinks = static function (string $text) use ($resolve, &$references): array {
            $links = [];
            preg_match_all('/(?<![\w\\\\])(?:\\\\?(?:[A-Za-z_]\w*\\\\)*[A-Z]\w*|self|static|parent)\b/', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$word, $offset]) {
                $target = $resolve($word);
                if ($target !== null) {
                    $references[$target] = ['target' => $target, 'kind' => 'type'];
                    $links[] = ['start' => $offset, 'end' => $offset + strlen($word), 'target' => $target];
                }
            }
            return $links;
        };
        $signature = &$symbol['signatures'][0];
        $signature['references'] = $typeLinks($signature['raw']);
        foreach ($signature['params'] as &$param) {
            if (isset($param['type'])) {
                $param['typeReferences'] = $typeLinks($param['type']);
            }
        }
        unset($param);
        if (isset($signature['returns'])) {
            $signature['returnsReferences'] = $typeLinks($signature['returns']);
        }
        if (isset($symbol['nativeDocumentation'])) {
            $symbol['packageDocumentation'] = documentSymbol($symbol, $resolve, $references, $recipes);
        } elseif (isset($result[$symbol['documentedBy'] ?? '']['nativeDocumentation'])) {
            $target = $symbol['documentedBy'];
            $references[$target] = ['target' => $target, 'kind' => 'see'];
            $symbol['doc'] = ['summary' => "Uses the contract of `$target`."];
            $symbol['packageDocumentation'] = 'Uses the contract of [`' . $target . '`](#' . anchor($target) . ').';
        }
        unset($references[$id]);
        $symbol['references'] = array_values($references);
        unset($signature);
    }
    unset($symbol);

    return $result;
}

function catalogueFields(array &$symbols): array
{
    $fields = [];
    foreach (Catalogue::FIELDS as $model => $definitions) {
        $modelName = substr($model, strrpos($model, '\\') + 1);
        $owner = 'LibTmux\\Query\\' . $modelName . 'Fields';
        $all = [];
        foreach ($definitions + (Catalogue::DERIVED[$model] ?? []) as $token => [$method, $kind]) {
            $all[$method] = ['token' => $token, 'value' => $kind, 'minimum' => $definitions[$token][2] ?? '3.3a', 'operators' => Catalogue::operators($kind)];
        }
        foreach (Catalogue::RELATIONS[$model] ?? [] as $relation => [$arity, $target]) {
            $all[$relation] = ['relation' => $arity, 'target' => $target];
        }
        foreach ($all as $method => $definition) {
            $id = "$owner::$method";
            if (!isset($symbols[$id])) {
                throw new RuntimeException("Missing catalogue declaration $id.");
            }
            $fieldAnchor = strtolower("field-$modelName-$method");
            $symbols[$id]['fieldGuideAnchor'] = $fieldAnchor;
            $fields[] = ['id' => $id, 'anchor' => $fieldAnchor, 'model' => $model] + $definition;
        }
    }

    return $fields;
}

function markdown(array $symbols): string
{
    $out = "# PHP API reference\n\nUse [observation fields](fields.md) to build a typed filter. Declarations link to their defining source, including methods supplied by traits.\n";
    $tasks = [
        'Start a private server' => 'LibTmux\Server::createPrivate',
        'Connect to an existing server' => 'LibTmux\Server::connect',
        'Select one result' => 'LibTmux\Query\Selection::one',
        'Capture a pane' => 'LibTmux\PaneTarget::capture',
        'Save a filter' => 'LibTmux\Query\FilterCodec::encode',
        'Read batch receipts' => 'LibTmux\Server::batch',
        'Watch pane output' => 'LibTmux\Server::watchOutput',
        'Retain a program result' => 'LibTmux\Server::startProgram',
    ];
    $out .= "\n";
    foreach ($tasks as $label => $symbol) {
        $out .= "- [$label](#{$symbols[$symbol]['anchor']})\n";
    }
    foreach ($symbols as $s) {
        $id = $s['id'];
        $source = $s['source'];
        $out .= "\n<a id=\"{$s['anchor']}\"></a>\n\n### `$id`\n\n```php\n" . $s['signatures'][0]['raw'] . "\n```\n";
        if (!empty($s['packageDocumentation'])) {
            $out .= "\n" . $s['packageDocumentation'] . "\n";
        }
        $links = [];
        if (isset($s['parent'])) {
            $links[] = '[Declaring type](#' . $symbols[$s['parent']]['anchor'] . ')';
        }
        foreach ($s['references'] as ['target' => $target, 'kind' => $kind]) {
            if ($kind === 'type') {
                $links[] = '[`' . $target . '`](#' . $symbols[$target]['anchor'] . ')';
            }
        }
        if (isset($s['fieldGuideAnchor'])) {
            $links[] = '[Observation field](fields.md#' . $s['fieldGuideAnchor'] . ')';
        }
        $links[] = "[Source](../{$source['file']}#L{$source['line']})";
        $out .= "\n" . implode(' · ', $links) . "\n";
    }

    return $out;
}

/** Render each tested recipe from its whole source file and the exact expected standard output. */
function examplesGuide(): string
{
    $titles = [
        'quickstart.php' => 'Start a private server',
        'ownership.php' => 'Discover a borrowed server',
        'select-pane.php' => 'Select exactly one pane',
        'split-and-capture.php' => 'Split a pane and capture its output',
        'filter-exchange.php' => 'Exchange a saved filter',
        'shared-links.php' => 'Traverse linked windows',
        'query-plan.php' => 'Inspect a live query plan',
        'layout.php' => 'Read pane geometry',
        'batch.php' => 'Run a batch',
        'recover-reference.php' => 'Recover after server replacement',
        'watch-output.php' => 'Read a live pane response',
        'retained-program.php' => 'Collect a short-lived program’s result',
    ];
    $recipes = json_decode(file_get_contents('examples/recipes.json'), true, flags: JSON_THROW_ON_ERROR);
    if (array_diff_key($recipes, $titles)) {
        throw new RuntimeException('Every tested recipe needs a section in the examples guide.');
    }
    $text = "# Run the PHP examples\n\nRun these programs from `vendor/libtmux/libtmux-php` in a Composer application, or from the root of a source checkout. Each one creates and closes a private tmux server.\n\n"
        . "`examples/bootstrap.php` finds Composer's autoloader for them. In your own program, require `vendor/autoload.php`.\n";
    foreach ($recipes as $file => $stdout) {
        if (!is_file("examples/$file") || !is_string($stdout)) {
            throw new RuntimeException("Missing example or expected output for $file.");
        }
        $text .= "\n## {$titles[$file]}\n";
        if ($file === 'query-plan.php') {
            $text .= "\n`explain()` makes no tmux calls. `fetch()` captures a full snapshot.\n"
                . "With a native predicate and a snapshot that contains panes, `fetch()`\n"
                . "also verifies the candidate IDs with tmux.\n";
        }
        if ($file === 'watch-output.php') {
            $pairs = array_map(static fn(array $pair): string => implode('/', $pair), Capabilities::FEATURES['pane-output']['clientDaemonPairs']);
            $text .= "\nInstall the optional event loop from your application's root. Supported tmux client/daemon pairs are "
                . implode(', ', $pairs) . ".\n\n```console\n$ composer require revolt/event-loop:^1\n```\n";
        }
        if ($file === 'retained-program.php') {
            $text .= "\nA retained program needs tmux " . Capabilities::FEATURES['program-owned']['since'] . " or later. An older daemon refuses the start.\n"
                . "One server handle has room for six open jobs. Close a job to make room for the next, also when its program has ended.\n\n"
                . "If another client copies the pane to a log with `pipe-pane`, wait for the job before you close it. Closing removes the pane, and the log loses what its command has not read.\n";
        }
        $text .= "\n[Open `examples/$file`](../../examples/$file)\n\n```console\n$ php examples/$file\n" . rtrim($stdout, "\n")
            . "\n```\n\n```php file=\"examples/$file\"\n```\n";
    }
    return $text . "\n[Select a pane from a snapshot](getting-started.md) · [Observation fields](../fields.md)\n";
}

$mode = $argv[1] ?? '';
if (!in_array($mode, ['--write', '--check', '--native'], true)) {
    throw new InvalidArgumentException('Use --write, --check or --native.');
}
if ($mode === '--native' && gitOutput('status', '--porcelain', '--untracked-files=normal') !== '') {
    throw new RuntimeException('Native extraction requires a clean PHP checkout.');
}
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src', FilesystemIterator::SKIP_DOTS));
$sources = [];
foreach ($files as $file) {
    if ($file->getExtension() === 'php' && $file->isFile() && !$file->isLink()) {
        $sources[$file->getPathname()] = file_get_contents($file->getPathname());
    }
}
ksort($sources, SORT_STRING);
$symbols = publicSymbols($root, $sources);
$fields = catalogueFields($symbols);
foreach (['docs/api.md' => markdown($symbols), 'docs/site/examples.md' => examplesGuide()] as $path => $reference) {
    if ($mode === '--write') {
        file_put_contents($path, $reference);
    } elseif (!is_file($path) || file_get_contents($path) !== $reference) {
        throw new RuntimeException("Regenerate $path with php scripts/site/export.php --write.");
    }
}
if ($mode === '--native') {
    $revision = gitOutput('rev-parse', 'HEAD');
    foreach ($symbols as &$symbol) {
        unset($symbol['packageDocumentation']);
        foreach ($symbol['doc']['examples'] ?? [] as $index => $example) {
            $symbol['doc']['examples'][$index]['sourceUrl'] = 'https://github.com/' . PACKAGE . "/blob/$revision/" . $example['sourceUrl'];
        }
    }
    unset($symbol);
    $documentation = ['docs/site/getting-started.md', 'docs/site/examples.md', 'docs/fields.md', 'docs/api.md',
        ...PACKAGE_SOURCE_DOCUMENTS];
    foreach (explode("\0", gitOutput('ls-files', '-z', '--', 'examples/*.php', 'examples/recipes.json', ...$documentation)) as $file) {
        if ($file !== '') {
            $sources[$file] = file_get_contents($file);
        }
    }
    ksort($sources, SORT_STRING);
    $inputs = [];
    foreach ($sources as $file => $source) {
        $inputs[] = ['path' => $file, 'sha256' => hash('sha256', $source)];
    }
    $artifact = ['schema' => 1, 'repository' => PACKAGE, 'revision' => $revision, 'exporter' => [
        'path' => EXPORTER, 'revision' => gitOutput('log', '-1', '--format=%H', '--', EXPORTER),
        'sha256' => hash_file('sha256', EXPORTER), 'php' => PHP_VERSION,
    ], 'inputs' => $inputs, 'sources' => $sources, 'symbols' => array_values($symbols), 'fields' => $fields];
    if (!is_dir('build/site')) {
        mkdir('build/site', 0o755, true);
    }
    file_put_contents('build/site/api.json', json_encode($artifact, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
}
printf("%d public declarations, %d catalogue fields\n", count($symbols), count($fields));
