<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\StaleReference;
use LibTmux\Exception\UnverifiableTarget;
use RuntimeException;
use Throwable;

/** @internal A hard link keeps a Linux socket inode from being reused while an observation is actionable. */
final class SocketLease
{
    public const int MAX_PATH_BYTES = 107;

    /** @var array<string, array{id: string, count: int}> Continuous pins of each device and inode in this process. */
    private static array $pins = [];

    public readonly string $id;
    private bool $closed = false;

    /** @param resource|null $directory An open directory pins its inode through cleanup. */
    private function __construct(
        public readonly string $published,
        public readonly string $alias,
        private readonly string $inode,
        private readonly mixed $directory,
    ) {
        self::$pins[$inode] ??= ['id' => bin2hex(random_bytes(16)), 'count' => 0];
        ++self::$pins[$inode]['count'];
        $this->id = self::$pins[$inode]['id'];
    }

    private function __clone() {}

    /** The owner has already admitted its foreground PID and generation through this link. */
    public static function owned(string $published, string $alias, int $device, int $inode): self
    {
        $lease = new self($published, $alias, "$device:$inode", null);
        $lease->assertFresh();

        return $lease;
    }

    public static function borrow(string $published): self
    {
        $inode = self::inode($published, 0o140000);
        if ($inode === null || !self::trustedDirectory(dirname($published))) {
            throw new UnverifiableTarget('Exact targets require a socket in a trusted directory.');
        }

        foreach (array_unique([sys_get_temp_dir(), dirname($published)]) as $parent) {
            $directory = rtrim($parent, '/') . '/lt-' . bin2hex(random_bytes(8));
            $alias = $directory . '/s';
            if (strlen($alias) > self::MAX_PATH_BYTES || !self::trustedDirectory($parent) || !@mkdir($directory, 0o700)) {
                continue;
            }
            $directoryFile = @fopen($directory, 'r');
            if ($directoryFile === false) {
                @rmdir($directory);
                continue;
            }
            // link() also requires the source and the private directory to be on the same filesystem.
            if (!@chmod($directory, 0o700) || !@link($published, $alias)) {
                fclose($directoryFile);
                @rmdir($directory);
                continue;
            }
            $linked = self::inode($alias, 0o140000);
            if ($linked === null) {
                // A link raced with a replaced pathname. This private directory belongs to this attempt.
                @unlink($alias);
                fclose($directoryFile);
                @rmdir($directory);
                throw new UnverifiableTarget('Could not verify the private socket link.');
            }
            $lease = new self($published, $alias, $linked, $directoryFile);
            try {
                if ($linked !== $inode) {
                    throw new StaleReference('The tmux generation changed while pinning its socket.');
                }
                $lease->assertFresh();

                return $lease;
            } catch (Throwable $failure) {
                $lease->close();
                throw $failure;
            }
        }

        throw new UnverifiableTarget('Cannot retain a private socket link on the tmux filesystem.');
    }

    public function assertFresh(): void
    {
        if ($this->closed || self::inode($this->published, 0o140000) !== $this->inode || self::inode($this->alias, 0o140000) !== $this->inode) {
            throw new StaleReference('The observed tmux generation no longer owns the published socket.');
        }
        $directory = dirname($this->alias);
        clearstatcache(true, $directory);
        $mode = @fileperms($directory);
        if ($mode === false || ($mode & 0o777) !== 0o700 || !self::trustedDirectory(dirname($this->published)) || !self::trustedDirectory($directory)) {
            throw new UnverifiableTarget('The socket directory can no longer protect the observed target.');
        }
    }

    /** Whether nothing is left at the published path. */
    public function removed(): bool
    {
        clearstatcache(true, $this->published);

        return @lstat($this->published) === false;
    }

    private static function inode(string $path, int $type): ?string
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat !== false && ($stat['mode'] & 0o170000) === $type ? $stat['dev'] . ':' . $stat['ino'] : null;
    }

    private static function trustedDirectory(string $directory): bool
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        if ($uid === false || !str_starts_with($directory, '/')) {
            return false;
        }
        $path = '/';
        foreach (explode('/', $directory) as $component) {
            if ($component === '' || $component === '.') {
                continue;
            }
            $path = $component === '..' ? dirname($path) : rtrim($path, '/') . '/' . $component;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000
                || ($stat['uid'] !== $uid && $stat['uid'] !== 0)
                || (($stat['mode'] & 0o022) !== 0 && ($stat['mode'] & 0o1000) === 0)) {
                return false;
            }
        }

        return true;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $directory = dirname($this->alias);
        $original = $this->directory === null ? false : fstat($this->directory);
        if ($original !== false && self::inode($directory, 0o040000) === $original['dev'] . ':' . $original['ino']) {
            if (self::inode($this->alias, 0o140000) === $this->inode && !@unlink($this->alias)) {
                throw new RuntimeException('Cannot remove the retained tmux socket link.');
            }
            if (!@rmdir($directory) && @scandir($directory) === ['.', '..']) {
                throw new RuntimeException('Cannot remove the private socket directory.');
            }
        }
        if ($this->directory !== null) {
            fclose($this->directory);
        }
        $pin = self::$pins[$this->inode];
        if ($pin['count'] === 1) {
            unset(self::$pins[$this->inode]);
        } else {
            --$pin['count'];
            self::$pins[$this->inode] = $pin;
        }
        $this->closed = true;
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Explicit close() reports filesystem failures.
        }
    }
}
