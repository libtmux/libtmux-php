<?php

declare(strict_types=1);

namespace LibTmux\Support;

use LibTmux\Exception\UnsupportedFeature;

/** @internal */
final class Capabilities
{
    public const array MINIMUM = [
        'buffer-delete-named' => '3.4',
        'buffer-rename' => '3.4',
        'run-shell-output-in-copy-mode' => '3.5',
    ];
    public const array EXCEPT = ['break-pane-misnames-windows' => ['3.7']];

    /** @param non-empty-list<string> $arguments */
    public static function requireCommand(array $arguments, string $release): void
    {
        $id = match ($arguments[0]) {
            'delete-buffer' => ($arguments[1] ?? null) === '-b' ? 'buffer-delete-named' : null,
            'set-buffer' => ($arguments[3] ?? null) === '-n' ? 'buffer-rename' : null,
            'run-shell' => 'run-shell-output-in-copy-mode',
            'break-pane' => 'break-pane-misnames-windows',
            default => null,
        };
        if ($id !== null && ((isset(self::MINIMUM[$id]) && !TmuxVersion::atLeast($release, self::MINIMUM[$id]))
            || in_array($release, self::EXCEPT[$id] ?? [], true))) {
            throw new UnsupportedFeature("tmux $release does not support the requested $id operation.");
        }
    }
}
