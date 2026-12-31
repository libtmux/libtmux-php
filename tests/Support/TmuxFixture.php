<?php

declare(strict_types=1);

namespace LibTmux\Tests\Support;

use LibTmux\Transport\Deadline;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class TmuxFixture
{
    private const array SELECTORS = [
        'TMUX',
        'TMUX_PANE',
        'LIBTMUX_SOCKET',
        'LIBTMUX_SOCKET_PATH',
        'LIBTMUX_SOCKET_NAME',
    ];

    public static function executable(): string
    {
        $value = getenv('LIBTMUX_TEST_TMUX');

        return $value !== false && trim($value) !== '' ? $value : 'tmux';
    }

    /** The release of the tmux under test, as `tmux -V` names it. */
    public static function release(): string
    {
        $process = new Process([self::executable(), '-V'], env: self::environment(), timeout: 3);
        $process->mustRun();
        if (preg_match('/\Atmux ([^\s]+)\n\z/', $process->getOutput(), $match) !== 1) {
            throw new RuntimeException('Cannot identify the tmux release under test.');
        }

        return $match[1];
    }

    public static function clearAmbientSelectors(): void
    {
        foreach (self::SELECTORS as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    /** Set PATH for programs that use the public server factory's default executable. */
    public static function prepareExampleEnvironment(): void
    {
        self::clearAmbientSelectors();
        $selected = self::executable();
        if ($selected !== 'tmux') {
            $binary = str_contains($selected, '/') ? $selected : (new ExecutableFinder())->find($selected);
            if (!is_string($binary) || !is_file($binary) || !is_executable($binary)) {
                throw new RuntimeException("Cannot execute the selected tmux: $selected.");
            }
            $directory = realpath(dirname($binary));
            if ($directory === false) {
                throw new RuntimeException("Cannot resolve the selected tmux directory: $selected.");
            }
            if (basename($binary) !== 'tmux') {
                $path = $directory . '/' . basename($binary);
                $directory = self::privateDirectory();
                $launcher = $directory . '/tmux';
                register_shutdown_function(static function () use ($directory, $launcher): void {
                    if (is_file($launcher)) {
                        unlink($launcher);
                    }
                    rmdir($directory);
                });
                file_put_contents($launcher, "#!/bin/sh\nexec " . escapeshellarg($path) . ' "$@"' . "\n");
                chmod($launcher, 0o700);
            }
            $path = $directory . PATH_SEPARATOR . getenv('PATH');
            putenv('PATH=' . $path);
            $_ENV['PATH'] = $_SERVER['PATH'] = $path;
        }
        putenv('LIBTMUX_TEST_TMUX');
        unset($_ENV['LIBTMUX_TEST_TMUX'], $_SERVER['LIBTMUX_TEST_TMUX']);
    }

    /** @return array<string, string|false> */
    public static function environment(): array
    {
        return array_replace(getenv(), array_fill_keys(self::SELECTORS, false));
    }

    public static function privateDirectory(?string $parent = null): string
    {
        $directory = rtrim($parent ?? sys_get_temp_dir(), '/') . '/libtmux-test-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0o700) || !chmod($directory, 0o700)) {
            throw new RuntimeException("Cannot create fixture directory '$directory'.");
        }

        return $directory;
    }

    /** @phpstan-impure */
    public static function command(string $socket, string ...$arguments): string
    {
        $process = new Process(
            [self::executable(), '-u', '-N', '-S', $socket, ...array_values($arguments)],
            env: self::environment(),
            timeout: 3,
        );
        $process->mustRun();

        return $process->getOutput();
    }

    /** @param array<string, string|false> $environment */
    public static function requireNamedSandbox(array $environment): void
    {
        $directory = $environment['TMUX_TMPDIR'] ?? false;
        if ($directory === false || trim($directory) === ''
            || ($environment['LIBTMUX_TEST_SANDBOX'] ?? false) !== $directory
            || !is_dir($directory) || (fileperms($directory) & 0o777) !== 0o700) {
            throw new RuntimeException('Named tmux fixtures require TMUX_TMPDIR and LIBTMUX_TEST_SANDBOX to select the same private directory.');
        }
    }

    /** @param callable(string, array<string, string|false>): void $use */
    public static function withNamedServer(callable $use, string $name = 'fixture', ?string $parent = null): void
    {
        $directory = self::privateDirectory($parent);
        $environment = self::environment();
        $environment['TMUX_TMPDIR'] = $environment['LIBTMUX_TEST_SANDBOX'] = $directory;
        $argv = [self::executable(), '-u', '-L', $name];
        $daemon = new Process([...$argv, '-D', '-f', '/dev/null'], env: $environment, timeout: null);
        $daemon->disableOutput();
        try {
            self::requireNamedSandbox($environment);
            $daemon->start();
            $deadline = Deadline::afterSeconds(5);
            do {
                $deadline->check();
                if (!$daemon->isRunning()) {
                    throw new RuntimeException('The named tmux fixture exited during startup.');
                }
                $probe = new Process([...$argv, '-N', 'display-message', '-p', '#{socket_path}'], env: $environment, timeout: 2);
                if ($probe->run() === 0) {
                    $directories = glob($directory . '/tmux-*', GLOB_ONLYDIR);
                    if ($directories === false || count($directories) !== 1) {
                        throw new RuntimeException('The named fixture has no unique socket directory.');
                    }
                    $use($directories[0] . '/' . $name, $environment);

                    return;
                }
                usleep(1_000);
            } while (true);
        } finally {
            self::requireNamedSandbox($environment);
            $daemon->stop(0.25);
            foreach (glob($directory . '/tmux-*', GLOB_ONLYDIR) ?: [] as $socketDirectory) {
                $socket = $socketDirectory . '/' . $name;
                if (file_exists($socket)) {
                    unlink($socket);
                }
                rmdir($socketDirectory);
            }
            rmdir($directory);
        }
    }
}
