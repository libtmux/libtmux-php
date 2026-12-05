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
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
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
            $reply = (new $engine())->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(2), ['PATH' => false, 'EMPTY' => '']);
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

    public function testADescendantHoldingStdoutCannotKeepTheDirectChildOrLoopAlive(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('This control needs pcntl_fork in the child.');
        }
        $directory = TmuxFixture::privateDirectory();
        $done = $directory . '/done';
        $release = $directory . '/release';
        $runner = new RevoltRunner();
        $watchers = EventLoop::getIdentifiers();
        try {
            $source = 'if (pcntl_fork() === 0) { $end = hrtime(true) + 3_000_000_000; while (!is_file($argv[1]) && hrtime(true) < $end) {usleep(1000);} touch($argv[2]); }';
            try {
                $runner->run([PHP_BINARY, '-r', $source, '--', $release, $done], Deadline::afterSeconds(2));
                self::fail('An open descendant pipe produced a complete receipt.');
            } catch (TransportFailure $error) {
                self::assertSame(DispatchState::Started, $error->dispatch);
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
}
