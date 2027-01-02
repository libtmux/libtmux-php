<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandRunner;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\ProcessScope;
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\ScopedCommandRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Revolt\EventLoop;
use RuntimeException;
use PHPUnit\Framework\TestCase;

final class CommandRunnerTest extends TestCase
{
    /** @return array<string, array{class-string<CommandRunner>}> */
    public static function engines(): array
    {
        return ['Symfony' => [SymfonyCommandRunner::class], 'Revolt' => [RevoltRunner::class]];
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testDrainsBothPipesWhileWritingBinaryInputAndReturnsTheChildStatus(string $engine): void
    {
        $source = <<<'PHP'
            for ($i = 0; $i < 40; ++$i) {
                fwrite(STDOUT, str_repeat('o', 8192));
                fwrite(STDERR, str_repeat('e', 8192));
            }
            echo stream_get_contents(STDIN), $argv[1], getenv('LIBTMUX_RUNNER_TEST');
            exit(23);
            PHP;
        $input = str_repeat("\0\xff\n", 80_000);
        $argv = [PHP_BINARY, '-r', $source, '--', "\xff a ; \$name"];
        $result = (new $engine())->run($argv, Deadline::afterSeconds(5), ['LIBTMUX_RUNNER_TEST' => ' env '], $input, output: new OutputPolicy(1_000_000, 1_000_000));

        self::assertSame($argv, $result->argv);
        self::assertSame(23, $result->exitCode);
        self::assertNull($result->terminationSignal);
        self::assertSame(DispatchState::Replied, $result->dispatch);
        self::assertGreaterThan(0.0, $result->durationSeconds);
        self::assertSame(str_repeat('o', 8192 * 40) . $input . "\xff a ; \$name env ", $result->stdout);
        self::assertSame(str_repeat('e', 8192 * 40), $result->stderr);
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testStreamingRetainsOnlyTheRequestedTail(string $engine): void
    {
        $chunks = '';
        $policy = new OutputPolicy(stdoutLimit: 6, tailBytes: 2, onStdout: static function (string $chunk) use (&$chunks): void {
            $chunks .= $chunk;
        });
        $result = (new $engine())->run([PHP_BINARY, '-r', 'echo "abcdef";'], Deadline::afterSeconds(5), output: $policy);
        self::assertSame('abcdef', $chunks);
        self::assertSame('ef', $result->stdout);
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testOverflowInEitherPipeTerminatesTheChild(string $engine): void
    {
        foreach (['STDOUT', 'STDERR'] as $stream) {
            $source = 'fwrite(' . $stream . ', "private-output"); sleep(30);';
            try {
                (new $engine())->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(5), output: new OutputPolicy(4, 4));
                self::fail('Excess output was accepted.');
            } catch (OutputLimitExceeded $failure) {
                self::assertSame(DispatchState::Started, $failure->dispatch);
                self::assertStringNotContainsString('private-output', $failure->getMessage());
            }
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testDeadlineAndCancellationReapASilentChild(string $engine): void
    {
        $directory = TmuxFixture::privateDirectory();
        $record = $directory . '/pid';
        try {
            foreach (['deadline', 'cancel'] as $cause) {
                $script = 'file_put_contents($argv[1], (string) getmypid()); sleep(30);';
                try {
                    (new $engine())->run(
                        [PHP_BINARY, '-r', $script, '--', $record],
                        Deadline::afterSeconds($cause === 'deadline' ? 0.35 : 5),
                        cancelled: static fn(): bool => $cause === 'cancel' && is_file($record),
                    );
                    self::fail('An interrupted command returned normally.');
                } catch (Cancelled|TimedOut $failure) {
                    self::assertInstanceOf($cause === 'cancel' ? Cancelled::class : TimedOut::class, $failure);
                    self::assertSame(DispatchState::Started, $failure->dispatch);
                    $pid = file_get_contents($record);
                    self::assertIsString($pid);
                    self::assertDirectoryDoesNotExist('/proc/' . $pid);
                    unlink($record);
                }
            }
        } finally {
            if (is_file($record)) {
                unlink($record);
            }
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testPredispatchCancellationAndExpiryLeaveNoChildEffect(string $engine): void
    {
        $directory = TmuxFixture::privateDirectory();
        $path = $directory . '/effect';
        try {
            foreach ([true, false] as $cancel) {
                try {
                    (new $engine())->run(
                        [PHP_BINARY, '-r', 'touch($argv[1]);', '--', $path],
                        Deadline::afterSeconds(0),
                        cancelled: static fn(): bool => $cancel,
                    );
                    self::fail('The child was admitted.');
                } catch (CancelledBeforeDispatch|TimedOut $failure) {
                    self::assertInstanceOf($cancel ? CancelledBeforeDispatch::class : TimedOut::class, $failure);
                    self::assertSame(DispatchState::NotStarted, $failure->dispatch);
                    self::assertFileDoesNotExist($path);
                }
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testVoluntary143AndSignal15KeepTheirOwnTerminalStatus(string $engine): void
    {
        foreach ([['exit 143', null], ['kill -TERM "$$"', 15]] as [$script, $signal]) {
            $reply = (new $engine())->run(['/bin/sh', '-c', $script], Deadline::afterSeconds(2));
            self::assertSame(143, $reply->exitCode);
            self::assertSame($signal, $reply->terminationSignal);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testReportsTheOriginalOutputCallbackFailure(string $engine): void
    {
        $original = new RuntimeException('consumer stopped');
        $source = 'fwrite(STDERR, "bytes"); sleep(10);';
        try {
            (new $engine())->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(2), output: new OutputPolicy(onStderr: static fn() => throw $original));
            self::fail('The failed consumer returned a result.');
        } catch (RuntimeException $failure) {
            self::assertSame($original, $failure);
        }
    }

    public function testBusyPipesLeaveAnotherHandleAndTimerRunnable(): void
    {
        $busy = new RevoltRunner();
        $other = new RevoltRunner();
        $done = false;
        $events = [];
        $source = 'for ($i = 0; $i < 100; ++$i) {fwrite(STDERR, str_repeat("x", 65536)); usleep(1000);} echo "done";';
        EventLoop::defer(static function () use ($other, &$done, &$events): void {
            $reply = $other->run([PHP_BINARY, '-r', 'echo "other";'], Deadline::afterSeconds(3));
            $events[] = [$reply->stdout, $done];
        });
        EventLoop::delay(0.01, static function () use (&$events, &$done): void {
            $events[] = ['timer', $done];
        });
        $count = 0;
        $policy = new OutputPolicy(stderrLimit: 6_553_600, tailBytes: 9, onStderr: static function (string $chunk) use (&$count): void {
            $count += strlen($chunk);
        });
        $reply = $busy->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(3), output: $policy);
        $done = true;
        self::assertSame('done', $reply->stdout);
        self::assertSame('xxxxxxxxx', $reply->stderr);
        self::assertSame(6_553_600, $count);
        self::assertContains(['timer', false], $events);
        self::assertContains(['other', false], $events);
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testInheritsCwdAndEnvironmentAndKeepsReadingAfterStdoutEof(string $engine): void
    {
        $directory = TmuxFixture::privateDirectory();
        $cwd = getcwd();
        self::assertIsString($cwd);
        $original = getenv('LIBTMUX_INHERIT_TEST');
        try {
            chdir($directory);
            putenv('LIBTMUX_INHERIT_TEST=inherited');
            $source = 'fclose(STDOUT); usleep(10000); fwrite(STDERR, serialize([getcwd(),getenv("LIBTMUX_INHERIT_TEST"),getenv("PATH"),getenv("EMPTY")]));';
            $reply = (new $engine())->run(
                [PHP_BINARY, '-r', $source],
                Deadline::afterSeconds(2),
                ['PATH' => false, 'EMPTY' => ''],
                cancelled: static function () use ($cwd): bool {
                    chdir($cwd);
                    putenv('LIBTMUX_INHERIT_TEST=changed during admission');
                    return false;
                },
            );
            self::assertSame('', $reply->stdout);
            self::assertSame(serialize([$directory, 'inherited', false, '']), $reply->stderr);
        } finally {
            putenv($original === false ? 'LIBTMUX_INHERIT_TEST' : 'LIBTMUX_INHERIT_TEST=' . $original);
            chdir($cwd);
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testUsesTheChildSearchPathForBareExecutables(string $engine): void
    {
        $directory = TmuxFixture::privateDirectory();
        $executable = 'libtmux-path-fixture';
        $parentPath = $directory . '/parent path';
        $childPath = $directory . '/child path';
        $cwd = getcwd();
        self::assertIsString($cwd);
        $originalPath = getenv('PATH');
        $originalEnv = $_ENV;
        try {
            mkdir($parentPath);
            mkdir($childPath);
            foreach ([$parentPath => 'parent', $childPath => 'child'] as $path => $marker) {
                $launcher = $path . '/' . $executable;
                file_put_contents($launcher, "#!/bin/sh\nprintf '%s' '$marker'\nexit 23\n");
                chmod($launcher, 0o700);
            }
            putenv('PATH=' . $parentPath);
            unset($_ENV['PATH']);
            chdir($directory);
            $runner = new $engine();
            self::assertInstanceOf(ScopedCommandRunner::class, $runner);
            $argv = [$executable];
            $deadline = Deadline::afterSeconds(2);
            $parent = $runner->run($argv, $deadline);
            $child = $runner->run($argv, $deadline, ['PATH' => 'child path']);
            $residentOutput = '';
            $resident = $runner->processes->open($argv, $deadline, ['PATH' => 'child path'], onStdout: static function (string $bytes) use (&$residentOutput): void {
                $residentOutput .= $bytes;
            });
            $resident->wait($deadline, null);
            self::assertSame('parent', $parent->stdout);
            self::assertSame('child', $child->stdout);
            self::assertSame('child', $residentOutput);
            self::assertSame($argv, $child->argv);
            self::assertSame(23, $child->exitCode);
            self::assertSame($parentPath, getenv('PATH'));

            chdir($childPath);
            $current = $runner->run($argv, $deadline, ['PATH' => '']);
            self::assertSame('child', $current->stdout);
            try {
                $runner->run($argv, $deadline, ['PATH' => false]);
                self::fail('The child found the executable after its PATH was removed.');
            } catch (TransportFailure $failure) {
                self::assertSame(DispatchState::NotStarted, $failure->dispatch);
            }
        } finally {
            chdir($cwd);
            putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
            $_ENV = $originalEnv;
            unlink($parentPath . '/' . $executable);
            unlink($childPath . '/' . $executable);
            rmdir($parentPath);
            rmdir($childPath);
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testRunnersInheritApplicationEnvironment(string $engine): void
    {
        $prefix = 'LIBTMUX_TEST_ENV_';
        $osNames = [$prefix . 'OS', $prefix . 'REMOVE', 'SYMFONY_DOTENV_VARS', $prefix . 'PUTENV'];
        $savedOs = array_map(getenv(...), $osNames);
        $savedEnv = $_ENV;
        $savedServer = $_SERVER;
        try {
            putenv($osNames[0] . '=os');
            putenv($osNames[1] . '=remove from OS');
            putenv($osNames[2] . '=' . $prefix . 'PUTENV,' . $prefix . 'REMOVE');
            putenv($osNames[3] . '=putenv only');
            $_ENV = array_replace($_ENV, [
                $prefix . 'APP' => 'app',
                $prefix . 'OS' => 'app wins',
                $prefix . 'OVERRIDE' => 'app cannot replace override',
                $prefix . 'REMOVE' => 'app cannot restore removed variable',
                $prefix . 'EMPTY' => '',
                $prefix . 'NUMBER' => 23,
                $prefix . 'FALSE' => false,
                $prefix . 'NULL' => null,
                $prefix . 'ARRAY' => ['not an environment value'],
                $prefix . 'STRINGABLE' => new class {
                    public function __toString(): string
                    {
                        return 'application string';
                    }
                },
                'SYMFONY_DOTENV_VARS' => implode(',', [$prefix . 'APP', $prefix . 'OVERRIDE', $prefix . 'REMOVE', $prefix . 'OS']),
            ]);
            $_SERVER[$prefix . 'SERVER'] = 'server-only';
            $names = ['APP', 'OS', 'OVERRIDE', 'REMOVE', 'EMPTY', 'NUMBER', 'FALSE', 'NULL', 'ARRAY', 'STRINGABLE', 'SERVER', 'PUTENV'];
            $source = 'echo serialize(array_map(getenv(...), array_slice($argv, 1)));';
            $argv = [PHP_BINARY, '-r', $source, '--', ...array_map(static fn(string $name): string => $prefix . $name, $names), 'SYMFONY_DOTENV_VARS'];
            $runner = new $engine();
            $overrides = [$prefix . 'OVERRIDE' => 'explicit', $prefix . 'REMOVE' => false];
            $expected = ['app', 'app wins', 'explicit', false, '', '23', false, '', false, 'application string', false, 'putenv only'];
            $composed = $runner->run($argv, Deadline::afterSeconds(2), $overrides);
            self::assertSame(serialize([...$expected, $prefix . 'APP,' . $prefix . 'OS']), $composed->stdout);

            unset($_ENV['SYMFONY_DOTENV_VARS']);
            $inherited = $runner->run($argv, Deadline::afterSeconds(2), $overrides);
            self::assertSame(serialize([...$expected, $prefix . 'PUTENV']), $inherited->stdout);

            foreach ([$prefix . 'REMOVE', false] as $marker) {
                $reply = $runner->run($argv, Deadline::afterSeconds(2), $overrides + ['SYMFONY_DOTENV_VARS' => $marker]);
                self::assertSame(serialize([...$expected, $marker]), $reply->stdout);
            }
        } finally {
            $_ENV = $savedEnv;
            $_SERVER = $savedServer;
            foreach ($osNames as $index => $name) {
                putenv($savedOs[$index] === false ? $name : $name . '=' . $savedOs[$index]);
            }
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testExpiryAfterPartialInputNeverRetriesTheChild(string $engine): void
    {
        $directory = TmuxFixture::privateDirectory();
        $file = $directory . '/input';
        try {
            $source = 'file_put_contents($argv[1], getmypid()." ".fread(STDIN, 5)."\n", FILE_APPEND); sleep(10);';
            try {
                (new $engine())->run([PHP_BINARY, '-r', $source, '--', $file], Deadline::afterSeconds(0.15), stdin: 'start' . str_repeat('x', 1_048_576));
                self::fail('A blocked stdin produced a receipt.');
            } catch (TimedOut $failure) {
                self::assertSame(DispatchState::Started, $failure->dispatch);
                $effect = file_get_contents($file);
                self::assertIsString($effect);
                self::assertMatchesRegularExpression('/\A[1-9][0-9]* start\n\z/', $effect);
                self::assertDirectoryDoesNotExist('/proc/' . explode(' ', $effect)[0]);
            }
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testAnExternalReaperLeavesTheExitUnknown(string $engine): void
    {
        if (!function_exists('pcntl_waitpid') || !function_exists('posix_kill')) {
            self::markTestSkipped('This control needs the pcntl and posix extensions.');
        }
        $directory = TmuxFixture::privateDirectory();
        $file = $directory . '/pid';
        try {
            $source = 'file_put_contents($argv[1], (string) getmypid()); sleep(10);';
            $reaped = false;
            try {
                (new $engine())->run(
                    [PHP_BINARY, '-r', $source, '--', $file],
                    Deadline::afterSeconds(2),
                    cancelled: static function () use ($file, &$reaped): bool {
                        $pid = @file_get_contents($file);
                        if (!$reaped && $pid !== false && ctype_digit($pid) && (int) $pid > 0) {
                            self::assertTrue(posix_kill((int) $pid, 15));
                            self::assertSame((int) $pid, pcntl_waitpid((int) $pid, $status));
                            $reaped = true;
                        }
                        return false;
                    },
                );
                self::fail('A child reaped by another owner received an invented exit status.');
            } catch (TransportFailure $failure) {
                self::assertTrue($reaped);
                self::assertSame(DispatchState::Started, $failure->dispatch);
                self::assertNull($failure->exitCode);
                self::assertNull($failure->terminationSignal);
            }
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testAThrownCancellationCallbackKeepsItsOriginalException(string $engine): void
    {
        $original = new \Symfony\Component\Process\Exception\RuntimeException('Application cancellation source failed.');
        $calls = 0;
        try {
            (new $engine())->run([PHP_BINARY, '-r', 'sleep(10);'], Deadline::afterSeconds(1), cancelled: static function () use ($original, &$calls): bool {
                if (++$calls === 2) {
                    throw $original;
                }
                return false;
            });
            self::fail('A failed cancellation source produced a result.');
        } catch (RuntimeException $error) {
            self::assertSame($original, $error);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOutputFailureSurvivesALaterCancellation(bool $yieldDuringCheck): void
    {
        $failure = new RuntimeException('The output consumer failed.');
        $observed = false;
        $policy = new OutputPolicy(onStdout: static function () use (&$observed, $failure): never {
            $observed = true;
            throw $failure;
        });
        $cancelled = static function () use (&$observed, $yieldDuringCheck): bool {
            if ($yieldDuringCheck) {
                $wait = EventLoop::getSuspension();
                EventLoop::delay(0.025, static fn() => $wait->resume());
                $wait->suspend();
            }
            return $observed;
        };
        try {
            (new RevoltRunner())->run(['/usr/bin/printf', 'x'], Deadline::afterSeconds(2), cancelled: $cancelled, output: $policy);
            self::fail('A failed output consumer returned a result.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function slowConsumers(): array
    {
        return ['completes' => [false, false], 'throws' => [true, false], 'overruns deadline' => [false, true]];
    }

    #[DataProvider('slowConsumers')]
    public function testASuspendedOutputConsumerOwnsItsChunkUntilItReturns(bool $throws, bool $expires): void
    {
        $runner = new RevoltRunner();
        $watchers = EventLoop::getIdentifiers();
        $descriptors = scandir('/proc/self/fd');
        self::assertIsArray($descriptors);
        $sentinel = new RuntimeException('late consumer failure');
        $received = '';
        $finished = false;
        $policy = new OutputPolicy(onStdout: static function (string $bytes) use (&$received, &$finished, $throws, $sentinel): void {
            $received .= $bytes;
            $wait = EventLoop::getSuspension();
            EventLoop::delay(0.4, static fn() => $wait->resume());
            $wait->suspend();
            $finished = true;
            if ($throws) {
                throw $sentinel;
            }
        });
        try {
            $reply = $runner->run(['/usr/bin/printf', 'A'], Deadline::afterSeconds($expires ? 0.15 : 2), output: $policy);
            self::assertFalse($throws || $expires, 'The child returned despite the interrupted consumer.');
            self::assertSame('A', $reply->stdout);
            self::assertTrue($finished);
        } catch (RuntimeException $failure) {
            if ($expires) {
                self::assertInstanceOf(TimedOut::class, $failure);
                self::assertSame(DispatchState::Started, $failure->dispatch);
                self::assertFalse($finished);
            } else {
                self::assertTrue($throws);
                self::assertSame($sentinel, $failure);
            }
        } finally {
            $end = Deadline::afterSeconds(1);
            while ($received !== '' && !$finished) {
                $end->check();
                $runner->processes->delay(0.005);
            }
        }
        self::assertSame('A', $received);
        self::assertSame($watchers, EventLoop::getIdentifiers());
        self::assertSame($descriptors, scandir('/proc/self/fd'));
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testDescendantOutputIsDrainedAfterTheDirectChildExits(string $engine): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('This control needs pcntl_fork in the child.');
        }
        $source = <<<'PHP'
            $pid = pcntl_fork();
            if ($pid === -1) {
                exit(70);
            }
            if ($pid === 0) {
                usleep(100000);
                fwrite(STDOUT, "\0late\xff");
                fwrite(STDERR, "late stderr");
                exit(0);
            }
            fwrite(STDOUT, "direct stdout");
            fwrite(STDERR, "direct stderr");
            exit(23);
            PHP;
        $result = (new $engine())->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(2));
        self::assertSame(DispatchState::Replied, $result->dispatch);
        self::assertSame(23, $result->exitCode);
        self::assertSame("direct stdout\0late\xff", $result->stdout);
        self::assertSame('direct stderrlate stderr', $result->stderr);
    }

    /** @param class-string<CommandRunner> $engine */
    #[DataProvider('engines')]
    public function testCollectsTheReplyWhenAChildClosesStdinEarly(string $engine): void
    {
        $reply = (new $engine())->run(
            [PHP_BINARY, '-r', 'fclose(STDIN); echo "ready"; exit(23);'],
            Deadline::afterSeconds(2),
            stdin: str_repeat('x', 1_048_576),
        );
        self::assertSame(DispatchState::Replied, $reply->dispatch);
        self::assertSame(23, $reply->exitCode);
        self::assertSame('ready', $reply->stdout);
    }

    /** @param class-string<CommandRunner> $engine */
    #[TestWith([SymfonyCommandRunner::class, false])]
    #[TestWith([SymfonyCommandRunner::class, true])]
    #[TestWith([RevoltRunner::class, false])]
    #[TestWith([RevoltRunner::class, true])]
    public function testADescendantHoldingStdoutCannotKeepTheDirectChildOrLoopAlive(string $engine, bool $signal): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('This control needs pcntl_fork in the child.');
        }
        $directory = TmuxFixture::privateDirectory();
        $done = $directory . '/done';
        $release = $directory . '/release';
        $runner = new $engine();
        $watchers = EventLoop::getIdentifiers();
        try {
            $source = <<<'PHP'
                if (pcntl_fork() === 0) {
                    $end = hrtime(true) + 3_000_000_000;
                    while (!is_file($argv[1]) && hrtime(true) < $end) {
                        usleep(1000);
                    }
                    touch($argv[2]);
                    exit(0);
                }
                if ($argv[3] === 'signal') {
                    pcntl_exec('/bin/sh', ['-c', 'kill -TERM $$']);
                    exit(70);
                }
                exit(23);
                PHP;
            try {
                $runner->run([PHP_BINARY, '-r', $source, '--', $release, $done, $signal ? 'signal' : 'exit'], Deadline::afterSeconds(2));
                self::fail('An open descendant pipe produced a complete receipt.');
            } catch (TransportFailure $error) {
                self::assertSame(DispatchState::Started, $error->dispatch);
                self::assertSame($signal ? 143 : 23, $error->exitCode);
                self::assertSame($signal ? 15 : null, $error->terminationSignal);
                self::assertStringContainsString('descendant held', $error->getMessage());
                self::assertFileDoesNotExist($done);
                self::assertSame($watchers, EventLoop::getIdentifiers());
            }
        } finally {
            touch($release);
            $end = Deadline::afterSeconds(2);
            while (!is_file($done)) {
                $end->check();
                usleep(1000);
            }
            unlink($done);
            unlink($release);
            rmdir($directory);
        }
    }

    public function testACloseDuringTheAdmissionCallbackRefusesTheChildBeforeDispatch(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $effect = $directory . '/effect';
        $runner = new RevoltRunner();
        try {
            $runner->run(['/usr/bin/touch', $effect], Deadline::afterSeconds(1), cancelled: static function () use ($runner): bool {
                EventLoop::defer($runner->processes->close(...));
                $suspension = EventLoop::getSuspension();
                EventLoop::delay(0.01, static fn() => $suspension->resume());
                $suspension->suspend();

                return false;
            });
            self::fail('A command started after close.');
        } catch (EndpointUnavailable $failure) {
            self::assertSame(DispatchState::NotStarted, $failure->dispatch);
            self::assertFileDoesNotExist($effect);
        } finally {
            $runner->processes->close();
            if (is_file($effect)) {
                unlink($effect);
            }
            rmdir($directory);
        }
    }

    public function testTheLastChildSlotRemainsAvailableOnTheHandleAndLoop(): void
    {
        $watchers = EventLoop::getIdentifiers();
        $handles = [];
        $children = [];
        $end = Deadline::afterSeconds(6);
        try {
            for ($handle = 0; $handle < 5; ++$handle) {
                $handles[] = $runner = new RevoltRunner();
                for ($i = 0; $i < ($handle === 4 ? 3 : 7); ++$i) {
                    $children[] = $runner->processes->open(['/bin/cat'], $end);
                }
                try {
                    $runner->processes->open(['/bin/cat'], $end);
                    self::fail('A resident child consumed the last ordinary command slot.');
                } catch (TransportFailure $failure) {
                    self::assertSame(DispatchState::NotStarted, $failure->dispatch);
                }
                self::assertSame(0, $runner->run(['/bin/true'], $end)->exitCode);
            }
        } finally {
            foreach ($handles as $runner) {
                $runner->processes->close();
            }
        }
        foreach ($children as $child) {
            self::assertDirectoryDoesNotExist('/proc/' . $child->pid);
        }
        self::assertSame($watchers, EventLoop::getIdentifiers());
    }

    public function testACancellationCallbackCanAskHowFarItsCommandHasGot(): void
    {
        $seen = [];
        $ask = static function () use (&$seen): bool {
            $seen[] = ProcessScope::progress();
            return false;
        };
        $runner = new RevoltRunner();
        try {
            $runner->run(['/bin/sleep', '0.1'], Deadline::afterSeconds(5), cancelled: $ask);
        } finally {
            $runner->processes->close();
        }
        self::assertSame(DispatchState::NotStarted, $seen[0] ?? null);
        self::assertSame(DispatchState::Started, $seen[count($seen) - 1] ?? null);
        $ask();
        self::assertNull($seen[count($seen) - 1], 'A callback that no runner asks has no state.');
    }

    public function testDispatchProgressStaysIsolatedAcrossSuspendedFibers(): void
    {
        $seen = [];
        /** @var list<DispatchState|null> $runnerStates */
        $runnerStates = [];
        $fiberA = new \Fiber(static function () use (&$seen): void {
            ProcessScope::ask(static function () use (&$seen): bool {
                $seen['a_before'] = ProcessScope::progress();
                \Fiber::suspend();
                $seen['a_after'] = ProcessScope::progress();
                return false;
            }, DispatchState::NotStarted);
            $seen['a_outside'] = ProcessScope::progress();
        });
        $fiberA->start();
        self::assertSame(DispatchState::NotStarted, $seen['a_before']);
        self::assertNull(ProcessScope::progress(), 'Progress from a suspended fiber must not leak outside it.');

        $runner = new RevoltRunner();
        try {
            $done = EventLoop::getSuspension();
            EventLoop::queue(static function () use ($runner, &$seen, &$runnerStates, $done): void {
                try {
                    ProcessScope::ask(static function () use (&$seen): bool {
                        $seen['b_inner'] = ProcessScope::progress();
                        return false;
                    }, DispatchState::Started);
                    $seen['b_after'] = ProcessScope::progress();
                    $runner->run(['/bin/sleep', '0.05'], Deadline::afterSeconds(5), cancelled: static function () use (&$runnerStates): bool {
                        $runnerStates[] = ProcessScope::progress();
                        return false;
                    });
                } finally {
                    $done->resume();
                }
            });
            $done->suspend();
        } finally {
            $runner->processes->close();
        }
        $fiberA->resume();

        self::assertSame(DispatchState::Started, $seen['b_inner']);
        self::assertNull($seen['b_after']);
        self::assertSame(DispatchState::NotStarted, $runnerStates[0] ?? null);
        self::assertSame(DispatchState::Started, $runnerStates[count($runnerStates) - 1] ?? null);
        self::assertSame(DispatchState::NotStarted, $seen['a_after'], 'Resuming a suspended fiber must see its own dispatch state.');
        self::assertNull($seen['a_outside']);
        self::assertNull(ProcessScope::progress());
    }

    public function testAChildThatStaysWaitsForShortCommandsInsteadOfBeingRefused(): void
    {
        $runner = new RevoltRunner();
        $end = Deadline::afterSeconds(10);
        try {
            $settle = self::sleepers($runner, '0.3', $end);
            $runner->processes->delay(0.05);
            $child = $runner->processes->open(['/bin/cat'], $end);
            for ($resident = 1; $resident < 7; ++$resident) {
                $runner->processes->open(['/bin/cat'], $end);
            }
            $child->close();
            $runner->processes->open(['/bin/cat'], $end);
            $settle();
            $this->expectException(TransportFailure::class);
            $this->expectExceptionMessage('This server handle has no place left');
            $runner->processes->open(['/bin/cat'], $end);
        } finally {
            $runner->processes->close();
        }
    }

    public function testAReservedPlaceOutlivesItsChildAndAFailedReservationTakesNone(): void
    {
        $runner = new RevoltRunner();
        $end = Deadline::afterSeconds(10);
        $places = 0;
        try {
            $settle = self::sleepers($runner, '0.4', $end);
            $runner->processes->delay(0.05);
            try {
                $runner->processes->reserve(Deadline::afterSeconds(0.05), null);
                self::fail('A place was given beyond the eighth child.');
            } catch (TimedOut) {
            }
            for (; $places < 7; ++$places) {
                $runner->processes->reserve($end, null);
            }
            $runner->processes->open(['/bin/cat'], $end, reserved: true)->close();
            $settle();
            $this->expectException(TransportFailure::class);
            $this->expectExceptionMessage('This server handle has no place left');
            $runner->processes->reserve($end, null);
        } finally {
            for (; $places > 0; --$places) {
                $runner->processes->release();
            }
            $runner->processes->close();
        }
    }

    public function testPendingInputRepliesAndSubscriptionsShareOneLoopBudget(): void
    {
        $a = (new RevoltRunner())->processes;
        $b = new RevoltRunner();
        $directory = TmuxFixture::privateDirectory();
        $file = $directory . '/effect';
        $a->reserveBytes(33_554_430);
        try {
            try {
                $b->run(['/usr/bin/touch', $file], Deadline::afterSeconds(2), stdin: 'abc');
                self::fail('Queued input exceeded the aggregate byte budget.');
            } catch (OutputLimitExceeded $failure) {
                self::assertSame(DispatchState::NotStarted, $failure->dispatch);
                self::assertFileDoesNotExist($file);
            }
            self::assertSame('ab', $b->run(['/usr/bin/printf', 'ab'], Deadline::afterSeconds(2))->stdout);
            try {
                $b->run(['/usr/bin/printf', 'abc'], Deadline::afterSeconds(2));
                self::fail('The reply exceeded the aggregate byte budget.');
            } catch (OutputLimitExceeded $failure) {
                self::assertSame(DispatchState::Started, $failure->dispatch);
            }
        } finally {
            $a->releaseBytes(33_554_430);
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
        for ($i = 0; $i < 64; ++$i) {
            $a->reserveSubscription();
        }
        try {
            $b->processes->reserveSubscription();
            self::fail('A 65th subscription was admitted on another handle.');
        } catch (OutputLimitExceeded $failure) {
            self::assertSame(DispatchState::NotStarted, $failure->dispatch);
        } finally {
            for ($i = 0; $i < 64; ++$i) {
                $a->releaseSubscription();
            }
        }
        $b->processes->reserveSubscription();
        $b->processes->releaseSubscription();
        self::assertSame('abc', $b->run(['/usr/bin/printf', 'abc'], Deadline::afterSeconds(2))->stdout);
    }

    public function testQueuedCommandsRespectBothCapsAndSettleOnClose(): void
    {
        $handles = [];
        $end = Deadline::afterSeconds(5);
        $watchers = EventLoop::getIdentifiers();
        $states = [];
        $waiting = [];
        try {
            for ($i = 0; $i < 4; ++$i) {
                $handles[] = $runner = new RevoltRunner();
                for ($j = 0; $j < 8; ++$j) {
                    EventLoop::defer(static function () use ($runner, $end, &$states): void {
                        try {
                            $runner->run(['/bin/sleep', '10'], $end);
                        } catch (EndpointUnavailable $failure) {
                            $states[] = $failure->dispatch;
                        }
                    });
                }
                for ($j = 0; $j < 64; ++$j) {
                    EventLoop::defer(static function () use ($runner, $end, &$waiting): void {
                        try {
                            $runner->run(['/bin/true'], $end);
                        } catch (EndpointUnavailable $failure) {
                            $waiting[] = $failure->dispatch;
                        }
                    });
                }
            }
            $handles[0]->processes->delay(0.02);
            foreach ([$handles[0], new RevoltRunner()] as $applicant) {
                try {
                    $applicant->run(['/bin/true'], $end);
                    self::fail('An over-capacity command was dispatched.');
                } catch (TransportFailure $failure) {
                    self::assertSame(DispatchState::NotStarted, $failure->dispatch);
                    self::assertStringContainsString('queue is full', $failure->getMessage());
                }
            }
            // Close every saturated handle before a free global slot could admit another handle.
            foreach ($handles as $runner) {
                EventLoop::defer($runner->processes->close(...));
            }
            $handles[0]->processes->delay(0.01);
        } finally {
            foreach ($handles as $runner) {
                $runner->processes->close();
            }
        }
        self::assertSame(array_fill(0, 32, DispatchState::Started), $states);
        self::assertSame(array_fill(0, 256, DispatchState::NotStarted), $waiting);
        self::assertSame($watchers, EventLoop::getIdentifiers());
    }

    /**
     * Start eight short commands, which take all eight places of a handle.
     *
     * @return \Closure(): void Wait until all of them have ended. Their fibers would throw if the handle closed first.
     */
    private static function sleepers(RevoltRunner $runner, string $seconds, Deadline $end): \Closure
    {
        /** @var \ArrayObject<int, true> $running */
        $running = new \ArrayObject();
        for ($command = 0; $command < 8; ++$command) {
            $running[$command] = true;
            EventLoop::queue(static function () use ($runner, $seconds, $end, $running, $command): void {
                $runner->run(['/bin/sleep', $seconds], $end);
                unset($running[$command]);
            });
        }
        return static function () use ($runner, $end, $running): void {
            while (count($running) > 0) {
                $end->check();
                $runner->processes->delay(0.005);
            }
        };
    }
}
