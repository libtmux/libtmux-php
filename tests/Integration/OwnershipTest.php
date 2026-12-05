<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedVersion;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class OwnershipTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOwnedPaneInheritsApplicationAndOsEnvironment(bool $live): void
    {
        $directory = TmuxFixture::privateDirectory();
        $receipt = $directory . '/environment';
        $names = ['LIBTMUX_PANE_APP', 'LIBTMUX_PANE_COLLIDE', 'LIBTMUX_PANE_PUTENV', 'LIBTMUX_PANE_EMPTY',
            'LIBTMUX_PANE_SERVER_ONLY', 'SYMFONY_DOTENV_VARS'];
        $savedEnv = $_ENV;
        $savedServer = $_SERVER;
        $savedOs = array_map(getenv(...), $names);
        $server = null;
        try {
            $_ENV[$names[0]] = 'app-only';
            $_ENV[$names[1]] = 'application-wins';
            $_ENV[$names[3]] = '';
            $_SERVER[$names[4]] = 'server-only';
            unset($_ENV[$names[2]], $_ENV[$names[5]]);
            putenv($names[1] . '=os-shadow');
            putenv($names[2] . '=putenv-only');
            putenv($names[5] . '=' . implode(',', [$names[0], $names[2], 'TMUX_PANE']));
            $tmux = TmuxFixture::executable();
            $server = $live ? Server::createPrivate($tmux, runner: new RevoltRunner()) : Server::createPrivate($tmux);
            $program = <<<'PHP'
                file_put_contents($argv[1], serialize(array_map(getenv(...), array_slice($argv, 2))));
                echo "environment recorded\n";
                fgets(STDIN);
                PHP;
            $target = $server->newSession('env', Program::argv(PHP_BINARY, '-r', $program, '--', $receipt, ...$names));
            $target->pane->waitForText('environment recorded', Deadline::afterSeconds(3));
            self::assertSame(
                serialize(['app-only', 'application-wins', 'putenv-only', '', false, $names[0] . ',' . $names[2]]),
                file_get_contents($receipt),
            );
        } finally {
            $server?->close();
            $_ENV = $savedEnv;
            $_SERVER = $savedServer;
            foreach ($names as $index => $name) {
                putenv($savedOs[$index] === false ? $name : $name . '=' . $savedOs[$index]);
            }
            if (is_file($receipt)) {
                unlink($receipt);
            }
            rmdir($directory);
        }
    }

    public function testStartupWaitAndConcurrentClosesLeaveTheApplicationLoopRunnable(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $launcher = $directory . '/tmux';
        $duringStartup = false;
        $watchers = EventLoop::getIdentifiers();
        $timer = EventLoop::repeat(0.005, static function () use ($directory, &$duringStartup): void {
            if (is_file($directory . '/starting') && !is_file($directory . '/ready')) {
                $duringStartup = true;
            }
        });
        $owner = null;
        try {
            $source = "#!/bin/sh\nif [ \"\$2\" = -D ]; then\n    touch " . escapeshellarg($directory . '/starting') . "\n    sleep 0.15\n    touch " . escapeshellarg($directory . '/ready') . "\nfi\nexec " . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n";
            file_put_contents($launcher, $source);
            chmod($launcher, 0o700);
            $owner = Server::createPrivate(executable: $launcher, runner: new RevoltRunner());
            self::assertTrue($duringStartup, 'No timer fired before the daemon bound its socket.');
            $owner->newSession('one');
            self::assertNotNull($owner->socketPath);
            $socket = $owner->socketPath;
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
            $second = false;
            $suspension = EventLoop::getSuspension();
            EventLoop::defer(static function () use ($owner, $socket, &$second, $suspension): void {
                try {
                    $owner->raw(['display-message', '-p', '#{pid}']);
                    self::fail('An operation ran while close was in progress.');
                } catch (EndpointUnavailable) {
                }
                $owner->close();
                self::assertDirectoryDoesNotExist(dirname($socket));
                $second = true;
                $suspension->resume();
            });
            $owner->close();
            $suspension->suspend();
            self::assertTrue($second);
            self::assertDirectoryDoesNotExist('/proc/' . $pid);
        } finally {
            $owner?->close();
            EventLoop::cancel($timer);
            foreach ([$launcher, $directory . '/starting', $directory . '/ready'] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
        self::assertSame($watchers, EventLoop::getIdentifiers());
    }

    public function testACancellationCallbackCannotCloseItsOwnServer(): void
    {
        $owner = Server::createPrivate(executable: TmuxFixture::executable(), runner: new RevoltRunner());
        try {
            $owner->newSession('still-alive');
            try {
                $owner->raw(['display-message', '-p', '#{pid}'], cancelled: static function () use ($owner): bool {
                    $owner->close();
                    return false;
                });
                self::fail('A callback closed its in-flight handle.');
            } catch (LogicException $failure) {
                self::assertStringContainsString('callback', $failure->getMessage());
            }
            self::assertSame("still-alive\n", $owner->raw(['display-message', '-p', '#{session_name}']));
        } finally {
            $owner->close();
        }
    }

    public function testTwoServersUsingOneRunnerHaveSeparateChildAllowances(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $gate = $directory . '/hold';
        $shared = new RevoltRunner();
        $servers = $replies = $errors = [];
        $watchers = EventLoop::getIdentifiers();
        $end = Deadline::afterSeconds(5);
        try {
            foreach (['a', 'b'] as $name) {
                $file = $directory . '/' . $name;
                $script = "#!/bin/sh\n"
                    . 'if [ "$5" = if-shell ] && [ -e ' . escapeshellarg($gate) . " ]; then\n"
                    . '    touch ' . escapeshellarg($file . '-') . "\$\$\n"
                    . '    while [ -e ' . escapeshellarg($gate) . " ]; do sleep 0.01; done\nfi\n"
                    . 'exec ' . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n";
                file_put_contents($file, $script);
                chmod($file, 0o700);
                $servers[$name] = Server::createPrivate($file, $end, runner: $shared);
                $servers[$name]->newSession($name);
            }
            touch($gate);
            foreach ($servers as $name => $server) {
                for ($i = 0; $i < 8; ++$i) {
                    EventLoop::defer(static function () use ($server, $name, &$replies, &$errors, $end): void {
                        try {
                            $replies[$name][] = $server->raw(['display-message', '-p', '#{pid}'], $end);
                        } catch (Throwable $failure) {
                            $errors[] = $failure;
                        }
                    });
                }
            }
            $start = Deadline::afterSeconds(1.5);
            do {
                $shared->processes->delay(0.005);
                $a = glob($directory . '/a-*');
                $b = glob($directory . '/b-*');
                self::assertIsArray($a);
                self::assertIsArray($b);
            } while ((count($a) < 7 || count($b) < 7) && $start->remainingSeconds() > 0);
            self::assertCount(7, $a);
            self::assertCount(7, $b);
            unlink($gate);
            while (count($replies['a'] ?? []) + count($replies['b'] ?? []) + count($errors) < 16) {
                $end->check();
                $shared->processes->delay(0.005);
            }
            self::assertSame([], $errors);
            self::assertCount(1, array_unique($replies['a']));
            self::assertCount(1, array_unique($replies['b']));
            self::assertNotSame($replies['a'][0], $replies['b'][0]);
        } finally {
            if (is_file($gate)) {
                unlink($gate);
            }
            foreach ($servers as $server) {
                $server->close();
            }
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        self::assertSame($watchers, EventLoop::getIdentifiers());
    }

    public function testDroppingTheLastServerHandleReapsItsOwnedDaemon(): void
    {
        foreach ([new SymfonyCommandRunner(), new RevoltRunner()] as $runner) {
            $owner = Server::createPrivate(executable: TmuxFixture::executable(), runner: $runner);
            $path = $owner->socketPath;
            self::assertNotNull($path);
            $pid = trim(TmuxFixture::command($path, 'display-message', '-p', '#{pid}'));
            try {
                unset($owner);
                gc_collect_cycles();
                self::assertDirectoryDoesNotExist('/proc/' . $pid);
                self::assertDirectoryDoesNotExist(dirname($path));
            } finally {
                if (file_exists($path)) {
                    TmuxFixture::command($path, 'kill-server');
                }
            }
        }
    }

    public function testPrivateDaemonDropsParentSocketSelectors(): void
    {
        $names = ['TMUX', 'TMUX_PANE', 'LIBTMUX_SOCKET', 'LIBTMUX_SOCKET_PATH', 'LIBTMUX_SOCKET_NAME'];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = getenv($name);
            putenv($name . '=parent-selector-sentinel');
        }
        try {
            $owner = Server::createPrivate(TmuxFixture::executable());
            try {
                self::assertNotNull($owner->socketPath);
                self::assertStringNotContainsString('parent-selector-sentinel', TmuxFixture::command($owner->socketPath, 'show-environment', '-g'));
            } finally {
                $owner->close();
            }
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testPrivateCreationRequiresCompleteTransportReplies(): void
    {
        foreach (['version', 'readiness'] as $phase) {
            $native = new SymfonyCommandRunner();
            $seen = new class {
                public ?string $directory = null;
            };
            $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($phase, $native, $seen): CommandResult {
                $reply = $native->run($argv, $deadline, $env, $stdin, $cancelled, $output);
                $version = end($argv) === '-V';
                if (!$version && isset($argv[4])) {
                    $seen->directory = dirname($argv[4]);
                }
                if ($version === ($phase === 'version')) {
                    return new CommandResult($argv, $reply->exitCode, $reply->stdout, $reply->stderr, $reply->durationSeconds, dispatch: DispatchState::Started);
                }

                return $reply;
            });
            try {
                Server::createPrivate(TmuxFixture::executable(), runner: $runner)->close();
                self::fail('An incomplete probe admitted a private server.');
            } catch (RuntimeException $error) {
                if ($phase === 'version') {
                    self::assertInstanceOf(TransportFailure::class, $error);
                    self::assertStringContainsString('complete reply', $error->getMessage());
                    self::assertNull($seen->directory);
                } else {
                    self::assertStringContainsString('complete reply', $error->getMessage());
                    self::assertNotNull($seen->directory);
                    self::assertDirectoryDoesNotExist($seen->directory);
                }
            }
        }
    }

    public function testAnInterruptedExecutableCheckNeverDispatchesCreation(): void
    {
        $runner = new CallbackRunner(static function (array $argv): never {
            self::assertSame(['tmux', '-V'], $argv);
            throw new Cancelled('Interrupted version probe.', DispatchState::Started);
        });
        try {
            Server::createPrivate(runner: $runner);
            self::fail('The cancelled probe admitted a server.');
        } catch (Cancelled $failure) {
            self::assertSame(DispatchState::NotStarted, $failure->dispatch);
        }
    }

    public function testBorrowerLeavesTheOwnedServerRunning(): void
    {
        $owner = Server::createPrivate(executable: TmuxFixture::executable());
        try {
            $path = $owner->socketPath;
            self::assertNotNull($path);
            self::assertSame(0o700, fileperms(dirname($path)) & 0o777);
            $pid = trim(TmuxFixture::command($path, 'display-message', '-p', '#{pid}'));
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $pid);
            $borrower = Server::connect(socketPath: $path, executable: TmuxFixture::executable());
            $borrower->close();
            $borrower->close();
            self::assertSame($pid . "\n", TmuxFixture::command($path, 'display-message', '-p', '#{pid}'));
        } finally {
            $owner->close();
        }
        $owner->close();
        self::assertDirectoryDoesNotExist('/proc/' . $pid);
        self::assertDirectoryDoesNotExist(dirname($path));
    }

    public function testClosingAnOwnerPreservesAReplacementSocketAndItsServer(): void
    {
        $owner = Server::createPrivate(executable: TmuxFixture::executable());
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $replacement = new Process(
            [TmuxFixture::executable(), '-D', '-f', '/dev/null', '-S', $path],
            env: TmuxFixture::environment(),
            timeout: null,
        );
        try {
            $original = trim(TmuxFixture::command($path, 'display-message', '-p', '#{pid}'));
            self::assertTrue(unlink($path));
            $replacement->start();
            self::waitForSocket($path, $replacement);
            TmuxFixture::command($path, 'set-option', '-g', '@sentinel', 'untouched');
            $owner->close();
            self::assertDirectoryDoesNotExist('/proc/' . $original);
            self::assertTrue($replacement->isRunning());
            self::assertSame("untouched\n", TmuxFixture::command($path, 'show-options', '-gqv', '@sentinel'));
        } finally {
            $owner->close();
            $replacement->stop(0.25);
            if (file_exists($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            }
        }
    }

    public function testRejectsAReplacementBoundAfterTheOriginalReadinessProbe(): void
    {
        $socket = null;
        $replacement = null;
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $environment, string $stdin, ?callable $cancelled, OutputPolicy $output) use (&$socket, &$replacement): CommandResult {
            $result = (new SymfonyCommandRunner())->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
            if ($replacement === null && in_array('run-shell', $argv, true) && $result->exitCode === 1 && str_starts_with($result->stderr, 'unknown command:')) {
                $socket = dirname($argv[4]) . '/s';
                self::assertTrue(unlink($socket));
                $replacement = new Process([TmuxFixture::executable(), '-D', '-S', $socket, '-f', '/dev/null'], env: TmuxFixture::environment(), timeout: null);
                $replacement->start();
                self::waitForSocket($socket, $replacement);
                TmuxFixture::command($socket, 'set-option', '-g', '@sentinel', 'untouched');
            }

            return $result;
        });
        try {
            try {
                Server::createPrivate(executable: TmuxFixture::executable(), runner: $runner);
                self::fail('A rebound socket was returned as a newly created daemon.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('changed during startup', $error->getMessage());
                self::assertIsString($socket);
                self::assertSame("untouched\n", TmuxFixture::command($socket, 'show-options', '-gqv', '@sentinel'));
            }
        } finally {
            $replacement?->stop(0.25);
            if (is_string($socket)) {
                if (file_exists($socket)) {
                    unlink($socket);
                }
                rmdir(dirname($socket));
            }
        }
    }

    /** @return list<array{string, bool}> */
    public static function clientDelays(): array
    {
        return [['0', true], ['0.4', true], ['2', false]];
    }

    #[DataProvider('clientDelays')]
    public function testInterruptionAfterTheRealDaemonBindsRemovesItsSocket(string $clientDelay, bool $cancel): void
    {
        $directory = TmuxFixture::privateDirectory();
        $program = $directory . '/tmux';
        $pathRecord = $directory . '/socket';
        $pidRecord = $directory . '/pid';
        try {
            // exec preserves the PID of the foreground process observed by the library.
            $script = "#!/bin/sh\n"
                . "if [ \"\$2\" = -D ]; then\n"
                . "    for last do :; done\n"
                . "    printf '%s' \"\$last\" > " . escapeshellarg($pathRecord) . "\n"
                . "    printf '%s' \"\$\$\" > " . escapeshellarg($pidRecord) . "\n"
                . "elif [ \"\$1\" != -V ]; then sleep $clientDelay; fi\nexec " . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n";
            file_put_contents($program, $script);
            chmod($program, 0o700);
            try {
                Server::createPrivate(executable: $program, deadline: Deadline::afterSeconds($cancel ? 5 : 0.4), cancelled: static function () use ($pathRecord, $cancel): bool {
                    $socket = @file_get_contents($pathRecord);
                    clearstatcache();

                    return $cancel && $socket !== false && $socket !== '' && file_exists($socket);
                });
                self::fail('Cancellation after socket creation returned a server.');
            } catch (Cancelled|TimedOut $interruption) {
                self::assertInstanceOf($cancel ? Cancelled::class : TimedOut::class, $interruption);
                $socket = file_get_contents($pathRecord);
                $pid = file_get_contents($pidRecord);
                self::assertIsString($socket);
                self::assertIsString($pid);
                self::assertDirectoryDoesNotExist(dirname($socket));
                self::assertDirectoryDoesNotExist('/proc/' . $pid);
            }
        } finally {
            foreach ([$program, $pathRecord, $pidRecord] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }

    public function testFailedForegroundStartupRetainsBoundedPrivateDiagnostics(): void
    {
        self::withStartupProgram('3.3a', false, static function (string $program): void {
            try {
                Server::createPrivate(executable: $program);
                self::fail('Failed daemon startup returned a server.');
            } catch (CommandFailed $failure) {
                self::assertSame(42, $failure->exitCode);
                self::assertSame(str_repeat('e', 4092) . 'tail', $failure->diagnostics()['stderr']);
                self::assertSame('private stdout', $failure->diagnostics()['stdout']);
                self::assertStringNotContainsString('private stdout', $failure->getMessage());
                self::assertStringNotContainsString('tail', $failure->getMessage());
            }
        });
    }

    public function testFailedStartupPreservesASocketItNeverIdentified(): void
    {
        self::withStartupProgram('3.3a', true, static function (string $program, string $directory): void {
            $replacement = null;
            $socket = null;
            try {
                $cancel = static function () use ($directory, &$socket, &$replacement): bool {
                    if (!is_file($directory . '/pid')) {
                        return false;
                    }
                    $socket = file_get_contents($directory . '/socket');
                    self::assertIsString($socket);
                    $replacement = new Process(
                        [TmuxFixture::executable(), '-D', '-f', '/dev/null', '-S', $socket],
                        env: TmuxFixture::environment(),
                        timeout: null,
                    );
                    $replacement->start();
                    self::waitForSocket($socket, $replacement);
                    TmuxFixture::command($socket, 'set-option', '-g', '@sentinel', 'untouched');

                    return true;
                };
                try {
                    Server::createPrivate(executable: $program, cancelled: $cancel);
                    self::fail('Cancelled startup returned a server.');
                } catch (Cancelled) {
                    self::assertIsString($socket);
                    self::assertSame("untouched\n", TmuxFixture::command($socket, 'show-options', '-gqv', '@sentinel'));
                }
            } finally {
                $replacement?->stop(0.25);
                if (is_string($socket)) {
                    if (file_exists($socket)) {
                        unlink($socket);
                    }
                    rmdir(dirname($socket));
                }
            }
        });
    }

    private static function waitForSocket(string $socket, Process $daemon): void
    {
        $deadline = Deadline::afterSeconds(5);
        do {
            $deadline->check();
            clearstatcache(true, $socket);
            if (file_exists($socket)) {
                return;
            }
            usleep(1_000);
        } while ($daemon->isRunning());

        self::fail('The foreground tmux fixture exited before binding its socket.');
    }

    /** @return list<array{string}> */
    public static function startupFailures(): array
    {
        return [['exit'], ['cancel'], ['timeout']];
    }

    #[DataProvider('startupFailures')]
    public function testReapsTheChildAndRemovesItsDirectoryAfterInterruptedStartup(string $cause): void
    {
        self::withStartupProgram('3.3a', $cause !== 'exit', function (string $program, string $directory) use ($cause): void {
            $this->expectException(match ($cause) {
                'cancel' => Cancelled::class,
                'timeout' => TimedOut::class,
                default => RuntimeException::class,
            });
            if ($cause === 'exit') {
                $this->expectExceptionMessage('status 42');
            }
            try {
                Server::createPrivate(
                    executable: $program,
                    deadline: Deadline::afterSeconds($cause === 'timeout' ? 1 : 5),
                    cancelled: static fn(): bool => $cause === 'cancel' && is_file($directory . '/pid'),
                );
            } finally {
                $pid = file_get_contents($directory . '/pid');
                $socket = file_get_contents($directory . '/socket');
                self::assertIsString($pid);
                self::assertIsString($socket);
                self::assertDirectoryDoesNotExist('/proc/' . $pid);
                self::assertDirectoryDoesNotExist(dirname($socket));
            }
        });
    }

    /** @return list<array{string}> */
    public static function unsupportedReleases(): array
    {
        return [['3.3'], ['2.9a'], ['next-3.9']];
    }

    #[DataProvider('unsupportedReleases')]
    public function testRefusesTheExecutableBeforeStartingAnyDaemon(string $release): void
    {
        self::withStartupProgram($release, false, function (string $program, string $directory): void {
            $this->expectException(UnsupportedVersion::class);
            try {
                Server::createPrivate(executable: $program);
            } finally {
                self::assertFileDoesNotExist($directory . '/pid');
            }
        });
    }

    public function testFixtureScrubsAmbientSelectorsForPhpAndItsChildren(): void
    {
        $selectors = ['TMUX', 'TMUX_PANE', 'LIBTMUX_SOCKET', 'LIBTMUX_SOCKET_PATH', 'LIBTMUX_SOCKET_NAME'];
        try {
            foreach ($selectors as $selector) {
                putenv($selector . '=ambient');
                $_ENV[$selector] = $_SERVER[$selector] = 'ambient';
            }
            $child = new Process(
                [PHP_BINARY, '-r', 'foreach (array_slice($argv, 1) as $key) { if (getenv($key) !== false) { exit(1); } }', ...$selectors],
                env: TmuxFixture::environment(),
            );
            self::assertSame(0, $child->run());
            TmuxFixture::clearAmbientSelectors();
            foreach ($selectors as $selector) {
                self::assertFalse(getenv($selector));
                self::assertArrayNotHasKey($selector, $_ENV);
                self::assertArrayNotHasKey($selector, $_SERVER);
            }
        } finally {
            TmuxFixture::clearAmbientSelectors();
        }
    }

    public function testFixtureSelectsANonblankExecutableVerbatim(): void
    {
        $previous = getenv('LIBTMUX_TEST_TMUX');
        try {
            putenv("LIBTMUX_TEST_TMUX= \t ");
            self::assertSame('tmux', TmuxFixture::executable());
            putenv('LIBTMUX_TEST_TMUX= tmux with spaces ');
            self::assertSame(' tmux with spaces ', TmuxFixture::executable());
        } finally {
            putenv($previous === false ? 'LIBTMUX_TEST_TMUX' : 'LIBTMUX_TEST_TMUX=' . $previous);
        }
    }

    public function testNamedFixtureChecksItsSandboxAndReapsItsDaemon(): void
    {
        $directory = null;
        $pid = null;
        TmuxFixture::withNamedServer(static function (string $socket, array $environment) use (&$directory, &$pid): void {
            $directory = $environment['TMUX_TMPDIR'];
            self::assertIsString($directory);
            self::assertSame($directory, $environment['LIBTMUX_TEST_SANDBOX']);
            self::assertSame($directory, dirname($socket, 2));
            self::assertSame('fixture', basename($socket));
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $pid);
        });
        self::assertIsString($directory);
        self::assertDirectoryDoesNotExist($directory);
        self::assertDirectoryDoesNotExist('/proc/' . $pid);
    }

    public function testNamedFixtureRefusesMismatchedAndBlankMarkers(): void
    {
        $directory = TmuxFixture::privateDirectory();
        try {
            foreach (['', ' ', $directory . '/other'] as $marker) {
                try {
                    TmuxFixture::requireNamedSandbox(['TMUX_TMPDIR' => $directory, 'LIBTMUX_TEST_SANDBOX' => $marker]);
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('LIBTMUX_TEST_SANDBOX', $error->getMessage());
                    continue;
                }
                self::fail('The named fixture accepted an invalid sandbox.');
            }
        } finally {
            rmdir($directory);
        }
    }

    /** @param callable(string, string): void $use */
    private static function withStartupProgram(string $release, bool $linger, callable $use): void
    {
        $directory = TmuxFixture::privateDirectory();
        $program = $directory . '/tmux';
        try {
            $source = <<<'PHP'
                if ($argv[1] === '-V') {
                    echo 'tmux ', RELEASE, "\n";
                    exit(0);
                }
                if (!in_array('-D', $argv, true)) {
                    exit(41);
                }
                $index = array_search('-S', $argv, true);
                file_put_contents(__DIR__.'/socket', $argv[$index + 1]);
                file_put_contents(__DIR__.'/pid', (string) getmypid());
                if (LINGER) {
                    sleep(30);
                }
                fwrite(STDOUT, 'private stdout');
                fwrite(STDERR, str_repeat('e', 8192) . 'tail');
                exit(42);
                PHP;
            file_put_contents($program, '#!' . PHP_BINARY . "\n<?php\n" . strtr($source, [
                'RELEASE' => var_export($release, true),
                'LINGER' => $linger ? 'true' : 'false',
            ]));
            chmod($program, 0o700);
            $use($program, $directory);
        } finally {
            foreach ([$program, $directory . '/socket', $directory . '/pid'] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}
