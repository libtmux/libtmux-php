<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;

/** @internal */
final class RawCommand
{
    private const array FIELDS = [
        '#{version}', '#{pid}', '#{start_time}', '#{session_id}', '#{session_name}', '#{window_id}',
        '#{window_index}', '#{pane_id}', '#{pane_title}', '#{client_name}',
    ];

    /**
     * @param array<array-key, mixed> $input
     * @return non-empty-list<string>
     */
    public static function validate(array $input): array
    {
        if (!array_is_list($input) || $input === []) {
            throw new InvalidArgumentException('Provide one tmux command as an argument list.');
        }
        $arguments = [];
        foreach ($input as $word) {
            if (!is_string($word) || str_contains($word, "\0")) {
                throw new InvalidArgumentException('A raw tmux command requires string operands without NUL bytes.');
            }
            $arguments[] = $word;
        }
        $count = count($arguments);
        $first = $arguments[1] ?? null;
        $second = $arguments[2] ?? null;
        $third = $arguments[3] ?? null;
        $name = $second !== null && preg_match('/\A@[a-zA-Z0-9_-]+\z/', $second) === 1 && $second !== OwnedDaemon::GENERATION_OPTION;
        $buffer = $second !== null && preg_match('/\A[a-zA-Z0-9_.-]+\z/', $second) === 1;
        switch ($arguments[0]) {
            case 'set-option':
                if ($count === 4 && $first === '-g' && $name) {
                    return $arguments;
                }
                break;
            case 'show-options':
                if ($count === 3 && $first === '-gqv' && $name) {
                    return $arguments;
                }
                break;
            case 'delete-buffer':
            case 'show-buffer':
                if ($count === 3 && $first === '-b' && $buffer) {
                    return $arguments;
                }
                break;
            case 'set-buffer':
                if ($first === '-b' && $buffer) {
                    if ($count === 4 && $third !== null) {
                        return ['set-buffer', '-b', $second, '--', $third];
                    }
                    if ($count === 5 && $third === '-n' && preg_match('/\A[a-zA-Z0-9_.-]+\z/', $arguments[4]) === 1) {
                        return $arguments;
                    }
                }
                break;
            case 'run-shell':
                if ($count === 2 && $first !== null && trim($first) !== '' && !str_starts_with($first, '-')) {
                    return ['run-shell', '--', CommandEncoding::formatLiteral($first)];
                }
                break;
            case 'break-pane':
                if ($count === 4 && $first === '-d' && $second === '-s' && $third !== null && preg_match('/\A%(0|[1-9][0-9]*)\z/', $third) === 1) {
                    return $arguments;
                }
                break;
            case 'display-message':
                if ($count === 3 && $first === '-p' && in_array($second, self::FIELDS, true)) {
                    return $arguments;
                }
                break;
            case 'has-session':
                if ($count === 3 && $first === '-t' && $second !== null && preg_match('/\A\$(0|[1-9][0-9]*)\z/', $second) === 1) {
                    return $arguments;
                }
                break;
            case 'list-sessions':
            case 'list-windows':
            case 'list-panes':
            case 'list-clients':
                if ($count === 1 || ($count === 3 && $first === '-F' && in_array($second, self::FIELDS, true))
                    || ($count === 4 && in_array($arguments[0], ['list-windows', 'list-panes'], true)
                        && $first === '-a' && $second === '-F' && in_array($third, self::FIELDS, true))) {
                    return $arguments;
                }
        }

        throw new InvalidArgumentException('This raw tmux command or argument shape is unsupported.');
    }
}
