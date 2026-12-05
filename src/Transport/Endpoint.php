<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Format\Records;
use UnexpectedValueException;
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
        $tmp = getenv('TMUX_TMPDIR');
        $tmux = $private ? false : getenv('TMUX');
        if ($tmux !== false && preg_match('/\A(.+)(,[0-9]+,[0-9]+)\z/s', $tmux, $parts) === 1) {
            $tmux = self::absolutePath($parts[1]) . $parts[2];
        }
        $this->environment = ($private ? self::PRIVATE_ENVIRONMENT : []) + [
            'TMUX' => $tmux,
            'TMUX_PANE' => getenv('TMUX_PANE'),
            'TMUX_TMPDIR' => $tmp === false || $tmp === '' ? $tmp : self::absolutePath($tmp),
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
            $socketPath = self::absolutePath($socketPath);
        }
        if ($socketName !== null) {
            self::validateArgument($socketName, 'socket name');
        }

        return new self(self::executablePath($executable), $socketPath, $socketName, $source);
    }

    public static function executablePath(string $executable): string
    {
        return str_contains($executable, '/') ? self::absolutePath($executable) : $executable;
    }

    private static function absolutePath(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        $cwd = getcwd();

        return $cwd === false ? throw new RuntimeException('Cannot resolve the working directory for the tmux endpoint.') : $cwd . '/' . $path;
    }

    /** @return non-empty-list<string> */
    public function argv(string ...$arguments): array
    {
        return $this->argvAt(null, ...$arguments);
    }

    /** @return non-empty-list<string> */
    public function argvAt(?string $socket, string ...$arguments): array
    {
        $socket ??= $this->socketPath;
        $selector = match (true) {
            $socket !== null => ['-S', $socket],
            $this->socketName !== null => ['-L', $this->socketName],
            default => [],
        };

        return [$this->executable, '-u', '-N', ...$selector, ...array_values($arguments)];
    }

    /** @param (callable(): bool)|null $cancelled */
    public function discoverSocket(CommandRunner $runner, DaemonIdentity $identity, Deadline $deadline, ?callable $cancelled): string
    {
        try {
            $result = $runner->run($this->argv('display-message', '-p', '"#{q:socket_path}"'), $deadline, $this->environment, cancelled: $cancelled, output: new OutputPolicy(4096, 4096));
        } catch (Cancelled) {
            throw new CancelledBeforeDispatch('The operation was cancelled during socket discovery.');
        } catch (TimedOut) {
            throw new TimedOut('The deadline expired during socket discovery.');
        } catch (OutputLimitExceeded) {
            throw new UnverifiableTarget('The socket discovery reply exceeded its byte limit.');
        }
        if ($result->dispatch !== DispatchState::Replied || $result->exitCode !== 0 || $result->terminationSignal !== null || $result->stderr !== '') {
            throw new UnverifiableTarget('Cannot discover the published tmux socket.');
        }
        $records = new Records(1, fieldLimit: SocketLease::MAX_PATH_BYTES, rowLimit: 4096, byteLimit: 4096, rowCountLimit: 1, release: $identity->release);
        try {
            $records->feed($result->stdout);
            $path = $records->finish()[0][0] ?? '';
        } catch (UnexpectedValueException) {
            throw new UnverifiableTarget('Malformed tmux socket discovery reply.');
        }
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new UnverifiableTarget('Cannot verify an absolute tmux socket path.');
        }

        return $path;
    }

    public static function validateArgument(string $value, string $name): void
    {
        if (trim($value) === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException("Provide a nonblank $name without NUL bytes.");
        }
    }
}
