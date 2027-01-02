<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedFeature;
use RuntimeException;

/** @internal Private launch state shared with the shell that becomes the user's program. */
final class ProgramGate
{
    private const string PID = '[1-9][0-9]{0,18}';
    // Under this name bash reads no file named in BASH_ENV. Its path would start it as bash.
    private const string SHELL = '/bin/sh';
    /** @var array<string, string> */
    private static array $qualified = [];
    private bool $registered = false;
    private string $exec;

    public function __construct(public readonly string $directory) {}

    /** @param (callable(): bool)|null $cancelled */
    public function prepare(CommandRunner $runner, Deadline $deadline, ?callable $cancelled): void
    {
        foreach ([self::SHELL, '/bin/cat', '/bin/mkdir', '/bin/sleep', '/bin/kill'] as $executable) {
            if (!is_executable($executable)) {
                throw new UnsupportedFeature("The retained program launcher requires $executable.");
            }
        }
        if (!mkdir($this->directory, 0o700)) {
            throw new RuntimeException('Cannot register the private program operation.');
        }
        $this->registered = true;
        clearstatcache(true);
        $stat = stat(self::SHELL);
        if ($stat === false) {
            throw new UnsupportedFeature('Cannot identify the program launcher.');
        }
        $identity = implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['ctime']]);
        if (isset(self::$qualified[$identity])) {
            $this->exec = self::$qualified[$identity];
            return;
        }
        foreach (['-x', 'a=b'] as $name) {
            if (!symlink(PHP_BINARY, $this->directory . '/' . $name)) {
                throw new RuntimeException('Cannot prepare the argv qualification.');
            }
        }
        // dash and bash differ on "exec --". Have the executed CLI report its original argv and PID.
        foreach (['exec "$@"', 'exec -- "$@"'] as $form) {
            $ok = true;
            foreach (['-x', 'a=b'] as $name) {
                $args = [$name, '-n', '-r', 'echo getmypid(), "\n", file_get_contents("/proc/self/cmdline");', '--', '', "a\xff b"];
                $reply = $runner->run(
                    [self::SHELL, '-c', 'printf "%s\n" "$$"; ' . $form, 'libtmux-check', ...$args],
                    $deadline,
                    ['PATH' => $this->directory],
                    cancelled: $cancelled,
                    output: new OutputPolicy(8192, 4096),
                );
                $parts = explode("\n", $reply->stdout, 3);
                if ($reply->exitCode !== 0 || $reply->terminationSignal !== null || count($parts) !== 3 || preg_match('/\A' . self::PID . '\z/', $parts[0]) !== 1
                    || $parts[0] !== $parts[1] || $parts[2] !== implode("\0", $args) . "\0") {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $this->exec = self::$qualified[$identity] = $form;
                return;
            }
        }
        throw new UnsupportedFeature('The selected shell could not preserve the program argv and PID.');
    }

    /** @return non-empty-list<string> */
    public function placeholder(): array
    {
        $stage = 'set -eu; /bin/mkdir -m 700 -- "$1/staged" || exit 125; printf "%s\n" "$$" > "$1/staged/pid"; exec /bin/cat -u';
        return [self::SHELL, '-c', $stage, 'libtmux-stage', $this->directory];
    }

    /** @return non-empty-list<string> */
    public function launch(Program $program): array
    {
        // A shell variable overwrites an exported one of the same name, and the program inherits the result.
        $stage = <<<'SH'
            set -eu
            /bin/mkdir -m 700 -- "$1/claimed" 2>/dev/null || exit 125
            printf '%s\n' "$$" > "$1/claimed/pid"
            libtmux_n=0
            while [ ! -f "$1/go" ]; do
                [ -d "$1" ] && [ "$libtmux_n" -lt 3000 ] || exit 125
                if [ -f "$1/mark" ] && [ ! -f "$1/claimed/marked" ]; then
                    /bin/cat -- "$1/mark"
                    : > "$1/claimed/marked"
                fi
                libtmux_n=$((libtmux_n + 1))
                /bin/sleep 0.01
            done
            shift
            SH;
        return [self::SHELL, '-c', $stage . "\n" . $this->exec, 'libtmux-program', $this->directory, ...$program->arguments];
    }

    public function claimedPid(bool $program): ?string
    {
        $path = $this->directory . ($program ? '/claimed/pid' : '/staged/pid');
        $value = @file_get_contents($path, length: 32);
        return is_string($value) && preg_match('/\A(' . self::PID . ')\n\z/', $value, $found) === 1 ? $found[1] : null;
    }

    public function markHistory(string $sequence): void
    {
        $pending = $this->directory . '/claimed/mark';
        if (file_put_contents($pending, $sequence) !== strlen($sequence) || !rename($pending, $this->directory . '/mark')) {
            throw new TransportFailure('The launcher could not mark its initial history.');
        }
    }

    public function historyMarked(): bool
    {
        $path = $this->directory . '/claimed/marked';
        clearstatcache(true, $path);
        return is_file($path);
    }

    public function release(): void
    {
        $stream = @fopen($this->directory . '/go', 'xe');
        if ($stream === false) {
            throw new TransportFailure('Cannot release the verified program launcher.');
        }
        fclose($stream);
    }

    public function close(): void
    {
        if (!$this->registered) {
            return;
        }
        foreach (['go', 'mark', 'claimed/mark', 'claimed/marked', 'claimed/pid', 'staged/pid', '-x', 'a=b'] as $name) {
            $path = $this->directory . '/' . $name;
            if (!@unlink($path) && @lstat($path) !== false) {
                throw new RuntimeException("Cannot remove private job file $path.");
            }
        }
        foreach ([$this->directory . '/claimed', $this->directory . '/staged', $this->directory] as $path) {
            if (!@rmdir($path) && is_dir($path)) {
                throw new RuntimeException("Cannot remove private job directory $path.");
            }
        }
    }
}
