<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CancelledBeforeDispatch;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedVersion;
use LibTmux\Server;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\DispatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionProtocolTest extends TestCase
{
    /** @return list<array{int,string,string,?int}> */
    public static function invalidReplies(): array
    {
        return [
            [0, '', 'unknown command: PREFIX3.8/123/456' . "\n", null],
            [1, 'noise', 'unknown command: PREFIX3.8/123/456' . "\n", null],
            [1, '', 'unknown command: PREFIX3.8/123/456' . "\n", 15],
            [1, '', 'unknown command: other-3.8/123/456' . "\n", null],
            [1, '', 'unknown command: PREFIX3.8/0/456' . "\n", null],
            [1, '', 'unknown command: PREFIX3.8/123/0' . "\n", null],
            [1, '', 'unknown command: PREFIX3.8/123/456', null],
            [1, '', 'unknown command: PREFIX3.8/123/456' . "\nextra\n", null],
            [1, '', 'unknown command: PREFIXnext-3.9/123/456' . "\n", null],
            [1, '', 'unknown command: PREFIX3.3/123/456' . "\n", null],
        ];
    }

    #[DataProvider('invalidReplies')]
    public function testRejectsAnUnverifiedDaemonBeforeSubmittingTheWrite(int $status, string $stdout, string $stderr, ?int $signal): void
    {
        $calls = 0;
        $runner = new CallbackRunner(static function (array $argv) use ($status, $stdout, $stderr, $signal, &$calls): CommandResult {
            ++$calls;
            self::assertContains('run-shell', $argv);
            $format = $argv[array_key_last($argv)];
            $prefix = strstr($format, '#{version}', true);
            self::assertIsString($prefix);

            return new CommandResult($argv, $status, $stdout, str_replace('PREFIX', $prefix, $stderr), 0.01, $signal);
        });
        $server = Server::connect(socketPath: '/var/empty/missing', runner: $runner);
        self::assertSame(0, $calls);
        try {
            $server->raw(['set-option', '-g', '@sentinel', 'changed']);
            self::fail('An unverified daemon received the write.');
        } catch (TransportFailure $failure) {
            if (str_contains($stderr, 'next-3.9') || str_contains($stderr, 'PREFIX3.3/')) {
                self::assertInstanceOf(UnsupportedVersion::class, $failure);
            } else {
                self::assertSame(TransportFailure::class, $failure::class);
                self::assertStringContainsString('malformed', $failure->getMessage());
            }
            self::assertSame(DispatchState::NotStarted, $failure->dispatch);
        }
        self::assertSame(1, $calls);
    }

    public function testCancellingAProbeLeavesTheRequestedMutationUnstarted(): void
    {
        $runner = new CallbackRunner(static function (array $argv): never {
            self::assertContains('run-shell', $argv);
            throw new Cancelled('Probe cancelled.', DispatchState::Started);
        });
        try {
            Server::connect(runner: $runner)->raw(['set-option', '-g', '@sentinel', 'changed']);
            self::fail('Cancellation during admission was lost.');
        } catch (CancelledBeforeDispatch $failure) {
            self::assertSame(DispatchState::NotStarted, $failure->dispatch);
        }
    }
}
