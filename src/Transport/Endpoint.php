<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use RuntimeException;

/** @internal */
final readonly class Endpoint
{
    public const array PRIVATE_ENVIRONMENT = [
        'TMUX' => false, 'TMUX_PANE' => false, 'LIBTMUX_SOCKET' => false,
        'LIBTMUX_SOCKET_PATH' => false, 'LIBTMUX_SOCKET_NAME' => false,
    ];

    /** @var array<string, string|false> */
    public array $environment;

    private function __construct(
        public string $executable,
        public ?string $socketPath,
        public ?string $socketName,
        public string $source,
        bool $private = false,
    ) {
        $this->environment = ($private ? self::PRIVATE_ENVIRONMENT : []) + [
            'TMUX' => getenv('TMUX'),
            'TMUX_PANE' => getenv('TMUX_PANE'),
            'TMUX_TMPDIR' => getenv('TMUX_TMPDIR'),
        ];
    }

    public static function privateSocket(string $executable, string $path): self
    {
        return new self($executable, $path, null, 'explicit', true);
    }

    public static function select(string $executable, ?string $socketPath = null, ?string $socketName = null): self
    {
        self::validateArgument($executable, 'tmux executable');
        if ($socketPath !== null && $socketName !== null) {
            throw new InvalidArgumentException('Choose one of socketPath and socketName.');
        }
        $source = 'explicit';
        if ($socketPath === null && $socketName === null) {
            $path = getenv('LIBTMUX_SOCKET_PATH');
            $name = getenv('LIBTMUX_SOCKET');
            if ($path !== false && trim($path) !== '') {
                $socketPath = $path;
                $source = 'env-socket-path';
            } elseif ($name !== false && trim($name) !== '') {
                $socketName = $name;
                $source = 'env-socket';
            } else {
                $source = 'tmux-choice';
            }
        }
        if ($socketPath !== null) {
            self::validateArgument($socketPath, 'socket path');
            if (!str_starts_with($socketPath, '/')) {
                $cwd = getcwd();
                if ($cwd === false) {
                    throw new RuntimeException('Cannot resolve the working directory for the tmux socket.');
                }
                $socketPath = $cwd . '/' . $socketPath;
            }
        }
        if ($socketName !== null) {
            self::validateArgument($socketName, 'socket name');
        }

        return new self($executable, $socketPath, $socketName, $source);
    }

    /** @return non-empty-list<string> */
    public function argv(string ...$arguments): array
    {
        $selector = match (true) {
            $this->socketPath !== null => ['-S', $this->socketPath],
            $this->socketName !== null => ['-L', $this->socketName],
            default => [],
        };

        return [$this->executable, '-u', '-N', ...$selector, ...array_values($arguments)];
    }

    public static function validateArgument(string $value, string $name): void
    {
        if (trim($value) === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException("Provide a nonblank $name without NUL bytes.");
        }
    }
}
