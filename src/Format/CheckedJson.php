<?php

declare(strict_types=1);

namespace LibTmux\Format;

use JsonException;
use UnexpectedValueException;

/** @internal */
final class CheckedJson
{
    public static function decode(string $json, int $byteLimit = 262144, int $depthLimit = 32): mixed
    {
        if ($depthLimit < 1) {
            throw new UnexpectedValueException('$: JSON depth limit must be positive.');
        }
        if (strlen($json) > $byteLimit) {
            throw new UnexpectedValueException('$: JSON byte limit exceeded.');
        }
        try {
            $value = json_decode($json, flags: JSON_THROW_ON_ERROR, depth: $depthLimit);
        } catch (JsonException $failure) {
            throw new UnexpectedValueException('$: ' . $failure->getMessage(), previous: $failure);
        }

        // Native decoding validates syntax and Unicode, but overwrites repeated object keys.
        $stack = [];
        $length = strlen($json);
        for ($i = 0; $i < $length; ++$i) {
            $byte = $json[$i];
            if ($byte === '{' || $byte === '[') {
                $stack[] = [];
            } elseif ($byte === '}' || $byte === ']') {
                array_pop($stack);
            } elseif ($byte === '"') {
                $start = $i;
                while ($json[++$i] !== '"') {
                    if ($json[$i] === '\\') {
                        ++$i;
                    }
                }
                $next = $i + 1 + strspn($json, " \t\r\n", $i + 1);
                if (($json[$next] ?? '') === ':') {
                    $key = json_decode(substr($json, $start, $i - $start + 1), flags: JSON_THROW_ON_ERROR);
                    if (!is_string($key)) {
                        throw new UnexpectedValueException('$: Invalid JSON property.');
                    }
                    $level = count($stack) - 1;
                    if (isset($stack[$level][$key])) {
                        throw new UnexpectedValueException('$.' . $key . ': duplicate JSON property.');
                    }
                    $stack[$level][$key] = true;
                }
            }
        }

        return $value;
    }
}
