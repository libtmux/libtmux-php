<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TimedOut;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\TestCase;

final class CommandRunnerTest extends TestCase
{
    public function testDrainsBothPipesWhileWritingBinaryInputAndReturnsTheChildStatus(): void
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
        $argv = [PHP_BINARY, '-r', $source, '--', 'a ; $name'];
        $result = (new SymfonyCommandRunner())->run($argv, Deadline::afterSeconds(5), ['LIBTMUX_RUNNER_TEST' => ' env '], $input, output: new OutputPolicy(1_000_000, 1_000_000));

        self::assertSame($argv, $result->argv);
        self::assertSame(23, $result->exitCode);
        self::assertNull($result->terminationSignal);
        self::assertSame(DispatchState::Replied, $result->dispatch);
        self::assertGreaterThan(0.0, $result->durationSeconds);
        self::assertSame(str_repeat('o', 8192 * 40) . $input . 'a ; $name env ', $result->stdout);
        self::assertSame(str_repeat('e', 8192 * 40), $result->stderr);
    }

    public function testStreamingRetainsOnlyTheRequestedTail(): void
    {
        $chunks = '';
        $policy = new OutputPolicy(stdoutLimit: 6, tailBytes: 2, onStdout: static function (string $chunk) use (&$chunks): void {
            $chunks .= $chunk;
        });
        $result = (new SymfonyCommandRunner())->run([PHP_BINARY, '-r', 'echo "abcdef";'], Deadline::afterSeconds(5), output: $policy);
        self::assertSame('abcdef', $chunks);
        self::assertSame('ef', $result->stdout);
    }

    public function testOverflowInEitherPipeTerminatesTheChild(): void
    {
        foreach (['STDOUT', 'STDERR'] as $stream) {
            $source = 'fwrite(' . $stream . ', "private-output"); sleep(30);';
            try {
                (new SymfonyCommandRunner())->run([PHP_BINARY, '-r', $source], Deadline::afterSeconds(5), output: new OutputPolicy(4, 4));
                self::fail('Excess output was accepted.');
            } catch (OutputLimitExceeded $failure) {
                self::assertSame(DispatchState::Started, $failure->dispatch);
                self::assertStringNotContainsString('private-output', $failure->getMessage());
            }
        }
    }

    public function testDeadlineAndCancellationReapASilentChild(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $record = $directory . '/pid';
        try {
            foreach (['deadline', 'cancel'] as $cause) {
                $script = 'file_put_contents($argv[1], (string) getmypid()); sleep(30);';
                try {
                    (new SymfonyCommandRunner())->run(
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

    public function testPredispatchCancellationAndExpiryLeaveNoChildEffect(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $path = $directory . '/effect';
        try {
            foreach ([true, false] as $cancel) {
                try {
                    (new SymfonyCommandRunner())->run(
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
}
