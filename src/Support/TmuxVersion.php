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
        if (!self::atLeast($release, self::MINIMUM)) {
            throw new UnsupportedVersion('tmux ' . self::MINIMUM . " or newer is required, found '$release'.");
        }
    }

    public static function atLeast(string $release, string $minimum): bool
    {
        return self::parts($release) >= self::parts($minimum);
    }

    /** @return array{int, int, string} */
    private static function parts(string $release): array
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})([a-z]?)\z/', $release, $parts) !== 1) {
            throw new UnsupportedVersion('Cannot qualify the tmux release. A stable major.minor release with an optional patch letter is required.');
        }

        return [(int) $parts[1], (int) $parts[2], $parts[3]];
    }
}
