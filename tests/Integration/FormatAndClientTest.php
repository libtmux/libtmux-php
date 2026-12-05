<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Format\Records;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Program;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class FormatAndClientTest extends TestCase
{
    public function testNativeQuotedBytesAcrossChunks(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $server->newSession('wire', Program::argv('cat', '-u'));
            $bytes = implode('', array_map(chr(...), range(1, 255))) . '\\n\\003 $variable \\$variable $' . '{name} \\a';
            $server->raw(['set-option', '-g', '@wire', $bytes]);
            self::assertNotNull($server->socketPath);
            $wire = TmuxFixture::command($server->socketPath, 'list-panes', '-a', '-F', '"#{q:@wire}"' . "\t" . '"#{q:@unset}"');
            $records = new Records(2, release: $server->snapshot()->release);
            foreach (str_split($wire, 3) as $chunk) {
                $records->feed($chunk);
            }
            self::assertSame([[$bytes, '']], $records->finish());
        } finally {
            $server->close();
        }
    }

    public function testOrdinaryAttachedClientBelongsToItsSession(): void
    {
        $binary = TmuxFixture::executable();
        $server = Server::createPrivate($binary);
        $path = $server->socketPath;
        self::assertNotNull($path);
        $input = new InputStream();
        $command = 'exec ' . escapeshellarg($binary) . ' -u -N -S ' . escapeshellarg($path) . ' attach-session -t ' . escapeshellarg('=work');
        $terminal = new Process(['script', '-qec', $command, '/dev/null'], env: ['TERM' => 'xterm-256color'] + TmuxFixture::environment(), input: $input, timeout: 5);
        try {
            $session = $server->newSession('work', Program::argv('cat', '-u'));
            $terminal->start();
            $deadline = Deadline::afterSeconds(3);
            do {
                self::assertTrue($terminal->isRunning(), 'Terminal exited: ' . trim($terminal->getOutput() . $terminal->getErrorOutput()));
                $client = $server->snapshot($deadline)->clients()->oneOrNull();
                if ($client !== null) {
                    break;
                }
                $deadline->check();
                usleep(2000);
            } while (true);
            self::assertGreaterThan(0, $client->pid);
            self::assertGreaterThan(0, $client->created);
            $observedSession = $client->session();
            self::assertNotNull($observedSession);
            self::assertSame($session->id->value, $observedSession->id->value);
            self::assertStringStartsWith('/dev/', $client->tty);
            TmuxFixture::command($path, 'detach-client', '-t', $client->name);
            self::assertSame(0, $terminal->wait());
            self::assertCount(0, $server->snapshot()->clients());
            self::assertSame('work', $observedSession->name);
        } finally {
            $input->close();
            $server->close();
            $terminal->stop(0.25);
        }
    }
}
