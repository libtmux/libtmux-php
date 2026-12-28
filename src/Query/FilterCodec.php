<?php

declare(strict_types=1);

namespace LibTmux\Query;

use InvalidArgumentException;
use LibTmux\Exception\UnrepresentableFilter;
use LibTmux\Format\Catalogue;
use LibTmux\Format\CheckedJson;
use LibTmux\Format\Scalar;
use LibTmux\Model\Client;
use LibTmux\Model\Observation;
use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\Model\Window;
use stdClass;
use UnexpectedValueException;

/** Convert a filter to and from the JSON that a {@link WireProfile} defines. */
final class FilterCodec
{
    /** Native Rust snapshot targets have scalar descriptors. Linked rows and graph relations use different peer types. */
    public const array TARGETS = [Pane::class => 'pane', Session::class => 'session', Window::class => 'window', Client::class => 'client'];
    /** The tmux formats that a {@link WireProfile::RustV1} document can compare, by model. */
    public const array FIELDS = [
        Pane::class => ['pane_id', 'pane_width', 'pane_height', 'pane_active', 'pane_dead', 'pane_title', 'pane_current_command', 'pane_left', 'pane_top'],
        Session::class => ['session_id', 'session_name', 'session_windows'],
        Window::class => ['window_id', 'window_name', 'window_width', 'window_height', 'window_panes'],
        Client::class => ['client_name', 'client_tty', 'client_pid'],
    ];

    private const int MAX_LIST = 128;
    private const int MAX_BYTES = 262144;
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Reload a saved filter for its declared observation model and wire profile. Malformed documents raise an invalid-argument exception.
     *
     * @template T of Observation
     * @param class-string<T> $model The class that the filter compares.
     * @param array<array-key, mixed>|string $document The JSON text, or the array decoded from it.
     * @param WireProfile $profile The format of the document.
     * @return Filter<T>
     * @throws UnrepresentableFilter The selected profile cannot represent the field, operand or expression.
     * @example ../../examples/filter-exchange.php
     */
    public static function decode(string $model, array|string $document, WireProfile $profile = WireProfile::RustV1): Filter
    {
        if (is_string($document)) {
            $input = CheckedJson::decode($document, self::MAX_BYTES, 80);
        } else {
            $size = 0;
            self::checkArrayInput($document, 0, $size);
            $input = $document;
        }
        $ts = $profile === WireProfile::TypeScriptV1;
        $map = self::properties($input, $ts ? ['version', 'model', 'where'] : ['version', 'target', 'expr'], '$');
        $target = self::TARGETS[$model] ?? null;
        if ($map['version'] !== 1 || $target === null || $map[$ts ? 'model' : 'target'] !== $target) {
            throw new InvalidArgumentException('$.target: unexpected version or target for selected wire profile.');
        }
        $budget = new WireBudget();
        if ($ts) {
            $where = self::properties($map['where'], ['pane_active'], '$.where');
            if ($model !== Pane::class || !in_array($where['pane_active'], ['0', '1'], true)) {
                throw new UnrepresentableFilter('$.where.pane_active: TS V1 expects pane activity as "0" or "1".');
            }
            $expression = Expression::scalar($model, 'pane_active', 'eq', [$where['pane_active'] === '1']);
        } else {
            $expression = self::readNode($model, $map['expr'], '$.expr', 0, $budget);
        }
        if (is_array($document) && strlen(json_encode($document, self::JSON_FLAGS)) > self::MAX_BYTES) {
            throw new InvalidArgumentException('$: encoded array exceeds the byte limit.');
        }

        return new Filter($model, $expression);
    }

    /**
     * Build the checked wire document for the chosen profile.
     *
     * @template T of object
     * @param Filter<T> $filter The filter to save.
     * @param WireProfile $profile The format to write.
     * @return array<string, mixed>
     * @throws UnrepresentableFilter Evaluate the predicate locally or choose a supported form.
     * @see self::encode()
     */
    public static function toArray(Filter $filter, WireProfile $profile = WireProfile::RustV1): array
    {
        $expression = $filter->expression;
        $target = self::TARGETS[$expression->model] ?? throw new UnrepresentableFilter('$.target: no corresponding peer snapshot target.');
        if ($profile === WireProfile::TypeScriptV1) {
            if ($expression->model !== Pane::class || $expression->op !== 'eq' || $expression->field !== 'pane_active') {
                throw new UnrepresentableFilter('$.where: the verified TS V1 profile accepts pane activity equality.');
            }

            return ['version' => 1, 'model' => 'pane', 'where' => ['pane_active' => $expression->values[0] ? '1' : '0']];
        }
        $budget = new WireBudget();
        $result = ['version' => 1, 'target' => $target, 'expr' => self::writeNode($expression, '$.expr', 0, $budget)];
        if (strlen(json_encode($result, self::JSON_FLAGS)) > self::MAX_BYTES) {
            throw new UnrepresentableFilter('$: encoded filter exceeds the byte limit.');
        }

        return $result;
    }

    /**
     * Save a filter as JSON in the selected wire profile. Use the same profile when reloading it.
     *
     * @template T of object
     * @param Filter<T> $filter The filter to save.
     * @param WireProfile $profile The format to write.
     * @throws UnrepresentableFilter Choose supported field predicates or evaluate the original filter locally.
     * @see self::decode()
     * @example ../../examples/filter-exchange.php
     */
    public static function encode(Filter $filter, WireProfile $profile = WireProfile::RustV1): string
    {
        return json_encode(self::toArray($filter, $profile), self::JSON_FLAGS);
    }

    /** @param class-string<Observation> $model */
    private static function readNode(string $model, mixed $raw, string $path, int $depth, WireBudget $budget): Expression
    {
        $budget->node($path, $depth);
        $object = $raw instanceof stdClass ? get_object_vars($raw) : $raw;
        if (!is_array($object) || !is_string($object['op'] ?? null)) {
            throw new InvalidArgumentException("$path.op: expected an operator.");
        }
        $op = $object['op'];
        if ($op === 'and' || $op === 'or') {
            $map = self::properties($raw, ['op', 'args'], $path);
            $children = [];
            $items = self::items($map['args'], "$path.args");
            if (count($items) < 2) {
                throw new InvalidArgumentException("$path.args: Rust V1 junctions require at least two children.");
            }
            foreach ($items as $index => $child) {
                $children[] = self::readNode($model, $child, "$path.args[$index]", $depth + 1, $budget);
            }

            return Expression::group($model, $op, $children);
        }
        if ($op === 'not') {
            $map = self::properties($raw, ['op', 'expr'], $path);

            return Expression::group($model, $op, [self::readNode($model, $map['expr'], "$path.expr", $depth + 1, $budget)]);
        }
        $map = self::properties($raw, ['op', 'field', 'value'], $path);
        $field = $map['field'];
        if (!is_string($field)) {
            throw new InvalidArgumentException("$path.field: expected a native token.");
        }
        $kind = self::wireKind($model, $field, $op, $path);
        $rawValues = $op === 'in' ? self::items($map['value'], "$path.value") : [$map['value']];
        $values = [];
        foreach ($rawValues as $value) {
            $budget->operand("$path.value", $value);
            self::peerText($field, $value, $path);
            try {
                if ($kind === 'bool' && is_bool($value)) {
                    $values[] = $value;
                } elseif (in_array($kind, ['int', 'uint'], true) && is_string($value)) {
                    $number = Scalar::integer($value, $kind === 'int');
                    self::peerInteger($kind, $number, $path);
                    $values[] = $number;
                } elseif ($kind !== 'bool' && $kind !== 'int' && $kind !== 'uint' && is_string($value) && preg_match('//u', $value) === 1) {
                    $values[] = $value;
                } else {
                    throw new InvalidArgumentException('incorrect wire scalar type or invalid UTF-8');
                }
            } catch (InvalidArgumentException|UnexpectedValueException $failure) {
                throw new InvalidArgumentException("$path.value: " . $failure->getMessage(), previous: $failure);
            }
        }
        try {
            return Expression::scalar($model, $field, $op, $values);
        } catch (InvalidArgumentException $failure) {
            throw new InvalidArgumentException("$path.value: " . $failure->getMessage(), previous: $failure);
        }
    }

    /** @return array<string, mixed> */
    private static function writeNode(Expression $expression, string $path, int $depth, WireBudget $budget): array
    {
        $budget->node($path, $depth);
        $op = $expression->op;
        if ($op === 'and' || $op === 'or') {
            if ($expression->children === []) {
                $identity = self::FIELDS[$expression->model][0];
                $false = ['op' => 'in', 'field' => $identity, 'value' => []];
                if ($op === 'and') {
                    $budget->node("$path.expr", $depth + 1);
                }

                return $op === 'or' ? $false : ['op' => 'not', 'expr' => $false];
            }
            if (count($expression->children) === 1) {
                return self::writeNode($expression->children[0], $path, $depth + 1, $budget);
            }
            $args = [];
            self::items($expression->children, "$path.args");
            foreach ($expression->children as $index => $child) {
                $args[] = self::writeNode($child, "$path.args[$index]", $depth + 1, $budget);
            }

            return ['op' => $op, 'args' => $args];
        }
        if ($op === 'not') {
            return ['op' => $op, 'expr' => self::writeNode($expression->children[0], "$path.expr", $depth + 1, $budget)];
        }
        $kind = self::wireKind($expression->model, $expression->field, $op, $path);
        $values = [];
        self::items($expression->values, "$path.value");
        foreach ($expression->values as $value) {
            $budget->operand("$path.value", $value);
            self::peerText($expression->field, $value, $path);
            if (is_string($value) && preg_match('//u', $value) !== 1) {
                throw new UnrepresentableFilter("$path.value: text is not valid UTF-8.");
            }
            if (is_int($value)) {
                self::peerInteger($kind, $value, $path);
            }
            $values[] = is_int($value) ? (string) $value : $value;
        }

        return ['op' => $op, 'field' => $expression->field, 'value' => $op === 'in' ? $values : $values[0]];
    }

    private static function peerInteger(string $kind, int $number, string $path): void
    {
        if ($kind === 'uint' ? $number < 0 || $number > 4294967295 : $number < -2147483648 || $number > 2147483647) {
            throw new UnrepresentableFilter("$path.value: operand exceeds the peer field's integer range.");
        }
    }

    private static function peerText(string $field, mixed $value, string $path): void
    {
        if ($field === 'pane_current_command' && $value === '') {
            throw new UnrepresentableFilter("$path.value: Rust treats an empty current command as absent.");
        }
    }

    /** @param class-string<Observation> $model */
    private static function wireKind(string $model, string $field, string $operator, string $path): string
    {
        $kind = Catalogue::fields($model)[$field][1] ?? '';
        if (!in_array($field, self::FIELDS[$model] ?? [], true) || !in_array($operator, self::wireOperators($kind), true)) {
            throw new UnrepresentableFilter("$path: $operator on $field has no qualified Rust V1 representation.");
        }

        return $kind;
    }

    /**
     * @internal
     * @return list<string>
     */
    public static function wireOperators(string $kind): array
    {
        // Rust checks the whole candidate for UTF-8. A PHP byte substring can match an invalid candidate.
        return array_values(array_diff(Catalogue::operators($kind), ['pcre', 'is_null', 'contains', 'starts_with', 'ends_with']));
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function properties(mixed $object, array $keys, string $path): array
    {
        $map = $object instanceof stdClass ? get_object_vars($object) : $object;
        if (!is_array($map) || count($map) !== count($keys)) {
            throw new InvalidArgumentException("$path: unexpected object shape.");
        }
        $result = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $map)) {
                throw new InvalidArgumentException("$path.$key: missing property.");
            }
            $result[$key] = $map[$key];
        }

        return $result;
    }

    /** @return list<mixed> */
    private static function items(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_LIST) {
            throw new InvalidArgumentException("$path: expected a bounded list.");
        }

        return $value;
    }

    private static function checkArrayInput(mixed $value, int $depth, int &$bytes): void
    {
        $bytes += is_string($value) ? strlen($value) + 2 : 1;
        if ($depth > 80 || $bytes > self::MAX_BYTES) {
            throw new InvalidArgumentException('$: array exceeds the input limits.');
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $bytes += is_string($key) ? strlen($key) + 2 : 1;
                self::checkArrayInput($item, $depth + 1, $bytes);
            }
        } elseif (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('$: expected JSON-compatible scalar values and arrays.');
        }
    }
}
