<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use InvalidArgumentException;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class AdmissionTest extends TestCase
{
    private ?Process $replacement = null;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testMissingExecutableAndAProgramReturning127HaveDistinctDiagnoses(bool $owned): void
    {
        $directory = TmuxFixture::privateDirectory();
        $program = 'tmux-probe-' . bin2hex(random_bytes(8));
        $file = $directory . '/' . $program;
        $path = getenv('PATH');
        $open = static function (string $executable) use ($owned, $directory): void {
            $handle = $owned ? Server::createPrivate($executable) : Server::connect(socketPath: $directory . '/missing', executable: $executable);
            try {
                $handle->snapshot();
            } finally {
                $handle->close();
            }
        };
        try {
            putenv('PATH=' . $directory . ':' . $path);
            foreach ([$program, $file] as $executable) {
                try {
                    $open($executable);
                    self::fail('A missing tmux executable was admitted.');
                } catch (EndpointUnavailable $error) {
                    self::assertStringContainsString($executable, $error->getMessage());
                    self::assertStringContainsString('executable', $error->getMessage());
                }
            }

            file_put_contents($file, "#!/bin/sh\nprintf 'real error' >&2\nexit 127\n");
            chmod($file, 0o700);
            foreach ([$program, $file] as $executable) {
                try {
                    $open($executable);
                    self::fail('An executable failure was discarded.');
                } catch (CommandFailed $error) {
                    self::assertSame(127, $error->exitCode);
                    self::assertSame('real error', $error->diagnostics()['stderr']);
                }
            }
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function testConnectResolvesTheExecutableAtFirstUse(): void
    {
        $owner = Server::createPrivate(TmuxFixture::executable());
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $directory = TmuxFixture::privateDirectory();
        $name = 'tmux-' . bin2hex(random_bytes(8));
        $originalPath = getenv('PATH');
        try {
            putenv('PATH=' . $directory . ':' . $originalPath);
            $borrower = Server::connect(socketPath: $path, executable: $name);
            file_put_contents($directory . '/' . $name, "#!/bin/sh\nexec " . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n");
            chmod($directory . '/' . $name, 0o700);
            try {
                self::assertSame(TmuxFixture::command($path, 'display-message', '-p', '#{pid}'), $borrower->raw(['display-message', '-p', '#{pid}']));
            } finally {
                $borrower->close();
            }
        } finally {
            putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
            $owner->close();
            unlink($directory . '/' . $name);
            rmdir($directory);
        }
    }

    public function testNamedBuffersShellOutputAndBreakPaneCheckTheDaemonBeforeEffects(): void
    {
        $server = Server::createPrivate(executable: TmuxFixture::executable());
        $path = $server->socketPath;
        self::assertNotNull($path);
        $directory = TmuxFixture::privateDirectory();
        $marker = $directory . '/shell';
        try {
            TmuxFixture::command($path, 'new-session', '-d');
            $release = trim(TmuxFixture::command($path, 'display-message', '-p', '#{version}'));
            foreach (['other', 'selected'] as $name) {
                $server->raw(['set-buffer', '-b', $name, $name]);
            }
            if (version_compare($release, '3.4', '<')) {
                foreach ([['delete-buffer', '-b', 'selected'], ['set-buffer', '-b', 'selected', '-n', 'renamed']] as $command) {
                    try {
                        $server->raw($command);
                        self::fail('An unavailable named buffer operation ran.');
                    } catch (UnsupportedFeature) {
                        self::assertSame('selected', $server->raw(['show-buffer', '-b', 'selected']));
                    }
                }
            } else {
                $server->raw(['set-buffer', '-b', 'selected', '-n', 'renamed']);
                self::assertSame('selected', $server->raw(['show-buffer', '-b', 'renamed']));
                $server->raw(['delete-buffer', '-b', 'renamed']);
                $names = TmuxFixture::command($path, 'list-buffers', '-F', '#{buffer_name}');
                self::assertSame("other\n", $names);
            }
            self::assertSame('other', $server->raw(['show-buffer', '-b', 'other']));
            $shell = "printf '%s\\n' '#{version}' && touch " . escapeshellarg($marker);
            if (version_compare($release, '3.5', '<')) {
                try {
                    $server->raw(['run-shell', $shell]);
                    self::fail('A legacy shell-output operation was admitted.');
                } catch (UnsupportedFeature) {
                    self::assertFileDoesNotExist($marker);
                }
            } else {
                self::assertSame("#{version}\n", $server->raw(['run-shell', $shell]));
                self::assertFileExists($marker);
            }
            $pane = trim(TmuxFixture::command($path, 'split-window', '-d', '-P', '-F', '#{pane_id}'));
            if ($release === '3.7') {
                try {
                    $server->raw(['break-pane', '-d', '-s', $pane]);
                    self::fail('The exact 3.7 break-pane operation was submitted.');
                } catch (UnsupportedFeature) {
                    self::assertSame("@0\n", TmuxFixture::command($path, 'list-windows', '-F', '#{window_id}'));
                }
            } else {
                $server->raw(['break-pane', '-d', '-s', $pane]);
                self::assertSame("@0\n@1\n", TmuxFixture::command($path, 'list-windows', '-F', '#{window_id}'));
                try {
                    $server->raw(['break-pane', '-d', '-s', '%999999']);
                    self::fail('The missing exact target was accepted.');
                } catch (TargetGone) {
                    self::assertSame("@0\n@1\n", TmuxFixture::command($path, 'list-windows', '-F', '#{window_id}'));
                }
            }
        } finally {
            $server->close();
            if (is_file($marker)) {
                unlink($marker);
            }
            rmdir($directory);
        }
    }

    public function testRawUserOptionsRoundTripBytesAndCannotBuildAnotherCommand(): void
    {
        $server = Server::createPrivate(executable: TmuxFixture::executable());
        try {
            foreach (['', ';', 'a\\;', "line\nnext", '#{version}', '" ; set-option -g @other yes'] as $value) {
                self::assertSame('', $server->raw(['set-option', '-g', '@test', $value]));
                self::assertSame($value . "\n", $server->raw(['show-options', '-gqv', '@test']));
            }
            self::assertNotNull($server->socketPath);
            $bytes = implode('', array_map(chr(...), range(1, 255)));
            $server->raw(['set-buffer', '-b', 'literal', $bytes]);
            self::assertSame($bytes, TmuxFixture::command($server->socketPath, 'save-buffer', '-b', 'literal', '-'));
            self::assertSame('', $server->raw(['show-options', '-gqv', '@other']));
            foreach ([
                ['set-option', '-g', '@test', 'bad', ';', 'set-option', '-g', '@other', 'yes'],
                ['if-shell', '-F', '1', 'set-option -g @other yes'],
                ['run-shell', '-C', 'set-option -g @other yes'],
                ['set-option', '-s', '@libtmux_generation', 'changed'],
                ['display-message', '-p', '#(printf unexpected)'],
            ] as $arguments) {
                try {
                    $server->raw($arguments);
                    self::fail('An unqualified command shape was admitted.');
                } catch (InvalidArgumentException) {
                    self::assertSame('', $server->raw(['show-options', '-gqv', '@other']));
                }
            }
        } finally {
            $server->close();
        }
    }

    public function testFailedExplicitSelectionDoesNotFallBackToTheEnvironment(): void
    {
        $server = Server::createPrivate(executable: TmuxFixture::executable());
        try {
            self::assertNotNull($server->socketPath);
            putenv('LIBTMUX_SOCKET_PATH=' . $server->socketPath);
            $fromEnvironment = Server::connect(executable: TmuxFixture::executable());
            self::assertSame('env-socket-path', $fromEnvironment->endpointSource);
            $fromEnvironment->close();
            $this->expectException(EndpointUnavailable::class);
            Server::connect(socketPath: $server->socketPath . ' absent ', executable: TmuxFixture::executable())->raw(['list-sessions']);
        } finally {
            putenv('LIBTMUX_SOCKET_PATH');
            $server->close();
        }
    }

    public function testSocketNamePathAndNativeDiscoveryStayInThePrivateSandbox(): void
    {
        TmuxFixture::withNamedServer(static function (string $socket, array $environment): void {
            $original = getenv();
            $keys = ['TMUX_TMPDIR', 'LIBTMUX_TEST_SANDBOX', 'LIBTMUX_SOCKET', 'LIBTMUX_SOCKET_PATH', 'LIBTMUX_SOCKET_NAME', 'TMUX'];
            try {
                TmuxFixture::requireNamedSandbox($environment);
                putenv('TMUX_TMPDIR=' . $environment['TMUX_TMPDIR']);
                putenv('LIBTMUX_TEST_SANDBOX=' . $environment['LIBTMUX_TEST_SANDBOX']);
                putenv('LIBTMUX_SOCKET=fixture');
                putenv("LIBTMUX_SOCKET_PATH= \t");
                $named = Server::connect(executable: TmuxFixture::executable());
                self::assertSame('env-socket', $named->endpointSource);
                $named->raw(['set-option', '-g', '@discovery', 'named']);
                putenv('LIBTMUX_SOCKET_PATH=' . $socket);
                putenv('LIBTMUX_SOCKET=absent');
                $path = Server::connect(executable: TmuxFixture::executable());
                self::assertSame('env-socket-path', $path->endpointSource);
                self::assertSame("named\n", $path->raw(['show-options', '-gqv', '@discovery']));
                putenv('LIBTMUX_SOCKET_PATH=' . $socket . ' trailing ');
                $literal = Server::connect(executable: TmuxFixture::executable());
                self::assertSame($socket . ' trailing ', $literal->socketPath);
                $explicit = Server::connect(socketName: 'fixture', executable: TmuxFixture::executable());
                self::assertSame('explicit', $explicit->endpointSource);
                self::assertSame("named\n", $explicit->raw(['show-options', '-gqv', '@discovery']));
                putenv('LIBTMUX_SOCKET_PATH');
                putenv('LIBTMUX_SOCKET');
                putenv('LIBTMUX_SOCKET_NAME=ignored-legacy-name');
                $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
                putenv("TMUX=$socket,$pid,0");
                $native = Server::connect(executable: TmuxFixture::executable());
                self::assertSame('tmux-choice', $native->endpointSource);
                self::assertSame("named\n", $native->raw(['show-options', '-gqv', '@discovery']));
            } finally {
                foreach ($keys as $key) {
                    putenv(array_key_exists($key, $original) ? $key . '=' . $original[$key] : $key);
                }
            }
        });
    }

    public function testVersionAndRefusedGenerationNeverTriggerOwnerHooks(): void
    {
        $owner = Server::createPrivate(executable: TmuxFixture::executable());
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $runner = new CallbackRunner(function (array $argv, Deadline $deadline, array $environment, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($path): CommandResult {
            if ($this->replacement === null && in_array('if-shell', $argv, true)) {
                unlink($path);
                $this->replacement = new Process([TmuxFixture::executable(), '-D', '-S', $path, '-f', '/dev/null'], env: TmuxFixture::environment(), timeout: null);
                $this->replacement->start();
                $ready = Deadline::afterSeconds(3);
                do {
                    $ready->check();
                    clearstatcache(true, $path);
                    usleep(1_000);
                } while (!file_exists($path));
                self::prepareHooks($path);
            }

            return (new SymfonyCommandRunner())->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
        });
        try {
            self::prepareHooks($path);
            $reader = Server::connect(socketPath: $path, executable: TmuxFixture::executable());
            self::assertSame("untouched\n", $reader->raw(['show-options', '-gqv', '@sentinel']));
            $reader->close();
            self::assertUnfired($path);
            $borrower = Server::connect(socketPath: $path, executable: TmuxFixture::executable(), runner: $runner);
            try {
                $borrower->raw(['set-option', '-g', '@sentinel', 'changed']);
                self::fail('A new listener inherited the observed admission.');
            } catch (StaleReference) {
                self::assertSame("untouched\n", TmuxFixture::command($path, 'show-options', '-gqv', '@sentinel'));
                self::assertUnfired($path);
            }
            // Positive controls demonstrate both global and session hooks.
            foreach (['$0', '$1'] as $target) {
                TmuxFixture::command($path, 'display-message', '-t', $target, '-p', 'control');
            }
            self::assertSame("yes\n", TmuxFixture::command($path, 'show-options', '-gqv', '@global_after'));
            self::assertSame("yes\n", TmuxFixture::command($path, 'show-options', '-gqv', '@session_after'));
            if (version_compare(trim(TmuxFixture::command($path, 'display-message', '-p', '#{version}')), '3.8', '>=')) {
                foreach (['$0', '$1'] as $target) {
                    $control = new Process([TmuxFixture::executable(), '-u', '-N', '-S', $path, 'show-options', '-t', $target, 'libtmux-nonexistent-option'], env: TmuxFixture::environment(), timeout: 3);
                    self::assertSame(1, $control->run());
                }
                self::assertSame("yes\n", TmuxFixture::command($path, 'show-options', '-gqv', '@global_error'));
                self::assertSame("yes\n", TmuxFixture::command($path, 'show-options', '-gqv', '@session_error'));
            }
            $borrower->close();
        } finally {
            $owner->close();
            $this->replacement?->stop(0.25);
            if ($this->replacement !== null && file_exists($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            }
        }
    }

    private static function prepareHooks(string $path): void
    {
        TmuxFixture::command($path, 'new-session', '-d', '-s', 'first');
        TmuxFixture::command($path, 'new-session', '-d', '-s', 'second');
        $release = trim(TmuxFixture::command($path, 'display-message', '-p', '#{version}'));
        TmuxFixture::command($path, 'set-option', '-g', '@sentinel', 'untouched');
        TmuxFixture::command($path, 'set-hook', '-g', 'after-display-message', 'set-option -g @global_after yes');
        TmuxFixture::command($path, 'set-hook', '-t', '$1', 'after-display-message', 'set-option -g @session_after yes');
        if (version_compare($release, '3.8', '>=')) {
            TmuxFixture::command($path, 'set-hook', '-g', 'command-error', 'set-option -g @global_error yes');
            TmuxFixture::command($path, 'set-hook', '-t', '$1', 'command-error', 'set-option -g @session_error yes');
        }
    }

    private static function assertUnfired(string $path): void
    {
        foreach (['@global_after', '@session_after', '@global_error', '@session_error'] as $hook) {
            self::assertSame('', TmuxFixture::command($path, 'show-options', '-gqv', $hook));
        }
    }
}
