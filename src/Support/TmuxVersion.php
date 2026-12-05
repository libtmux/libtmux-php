<?php

declare(strict_types=1);

namespace LibTmux\Support;

use LibTmux\Exception\UnsupportedVersion;

/** @internal */
final class TmuxVersion
{
    public const string MINIMUM = '3.3a';

    public static function requireCore(string $release): void
    {
        if (preg_match('/\A([0-9]+)\.([0-9]+)([a-z]?)\z/', $release, $parts) !== 1) {
            throw new UnsupportedVersion("Cannot qualify tmux release '$release'. A stable release is required.");
        }
        if ([(int) $parts[1], (int) $parts[2], $parts[3]] < [3, 3, 'a']) {
            throw new UnsupportedVersion('tmux ' . self::MINIMUM . " or newer is required, found '$release'.");
        }
    }
}
