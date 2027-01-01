<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnverifiableTarget;
use Throwable;

/** @internal A live slave descriptor prevents reuse of the execution's terminal number. */
final class TerminalPin
{
    private const string HOLDER = <<<'PHPCLI'
        $stat = file_get_contents('/proc/self/stat');
        $proc = explode(' ', substr($stat, strrpos($stat, ') ') + 2));
        if ((int) $proc[3] === getmypid()) { exit(1); }
        $stream = fopen($argv[1], 'rne');
        if ($stream === false) { exit(2); }
        $tty = fstat($stream);
        printf("%d/%d/%d\n", $tty['dev'], $tty['ino'], $tty['rdev']);
        fgets(STDIN);
        PHPCLI;

    /** @param int $device The terminal's device number, as `/proc/PID/stat` reports a process's controlling terminal. */
    private function __construct(public readonly string $tty, public readonly int $device, private readonly ChildProcess $holder) {}

    /** @param (callable(): bool)|null $cancelled */
    public static function open(ProcessScope $scope, string $tty, string $pid, Deadline $deadline, ?callable $cancelled): self
    {
        if (preg_match('~\A/dev/pts/(?:0|[1-9][0-9]*)\z~D', $tty) !== 1) {
            throw new UnverifiableTarget('The program terminal is outside the local devpts mount.');
        }
        $identity = self::identity($tty);
        if ($identity === null || self::identity("/proc/$pid/fd/0") !== $identity) {
            throw new UnverifiableTarget('The launcher does not own the selected local terminal.');
        }
        $reply = '';
        $child = $scope->open(
            [PHP_BINARY, '-n', '-r', self::HOLDER, '--', $tty],
            $deadline,
            cancelled: $cancelled,
            onStdout: static function (string $bytes) use (&$reply): void {
                if (strlen($reply) + strlen($bytes) > 128) {
                    throw new UnverifiableTarget('Invalid PTY holder reply.');
                }
                $reply .= $bytes;
            },
            // The job's own place covers it. A start opens its second pin after it closed the first.
            reserved: true,
        );
        try {
            while (true) {
                $scope->check($deadline, $cancelled);
                if (!$child->isRunning() || $child->failure() !== null) {
                    throw new UnverifiableTarget('The PTY holder exited before verifying its descriptor.');
                }
                if (str_ends_with($reply, "\n")) {
                    break;
                }
                $scope->delay(min(0.005, $deadline->remainingSeconds()));
            }
            if ($reply !== "$identity\n" || self::identity("/proc/$pid/fd/0") !== $identity || self::identity($tty) !== $identity) {
                throw new UnverifiableTarget('The program terminal changed during the descriptor handoff.');
            }
            return new self($tty, (int) substr($identity, (int) strrpos($identity, '/') + 1), $child);
        } catch (Throwable $failure) {
            $child->close();
            throw $failure;
        }
    }

    private static function identity(string $path): ?string
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        return $stat !== false && ($stat['mode'] & 0o170000) === 0o020000 ? $stat['dev'] . '/' . $stat['ino'] . '/' . $stat['rdev'] : null;
    }

    public function alive(): bool
    {
        return $this->holder->isRunning() && $this->holder->failure() === null;
    }

    public function check(DispatchState $state = DispatchState::NotStarted): void
    {
        if (!$this->alive()) {
            throw new TransportFailure('The descriptor holder for this program terminal was lost.', $state);
        }
    }

    public function close(): void
    {
        $this->holder->closeInput();
        $this->holder->close();
    }
}
