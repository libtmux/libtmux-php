<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\BatchState;
use LibTmux\Exception\PaneDied;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Query\SessionFields;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;
use LibTmux\Transport\ShellCommand;
use PHPUnit\Framework\TestCase;

final class ActionTest extends TestCase
{
    public function testExactProgramArgvAndEveryTerminalOctet(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $server = Server::createPrivate(TmuxFixture::executable());
        $operands = ['', ';', 'ends;', "\\;", '{a},b', '#{pane_id}', '#[bold]', '-x', "a\tb\nc", "OK'\""];
        try {
            $session = $server->newSession('name#{pane_id}#[red];', Program::argv('cat', '-u'));
            self::assertSame('name#{pane_id}#[red];', $server->snapshot()->sessions()->matching(SessionFields::id()->eq($session->id))->one()->name);
            $code = <<<'CHILD'
                $dir = $argv[1];
                system('stty raw -echo', $rc);
                if ($rc !== 0) exit(3);
                file_put_contents($dir.'/args', serialize(array_slice($argv, 2)));
                $out = '';
                while (strlen($out) < 257) {
                    $chunk = fread(STDIN, 257 - strlen($out));
                    if ($chunk === false || $chunk === '') exit(4);
                    $out .= $chunk;
                }
                file_put_contents($dir.'/out', $out);
                sleep(10);
                CHILD;
            $program = Program::argv(PHP_BINARY, '-r', $code, '--', $directory, ...$operands);
            $pane = $server->pane($server->snapshot()->panes()->one()->ref)->splitHorizontal($program, percent: 35);
            self::assertSame(serialize($operands), self::waitFile($directory . '/args'));
            $bytes = implode('', array_map(chr(...), range(0, 255)));
            $pane->sendText($bytes);
            $pane->sendKeys(Key::Enter);
            self::assertSame($bytes . "\r", self::waitFile($directory . '/out'));
        } finally {
            $server->close();
            foreach (['args', 'out'] as $file) {
                if (is_file($directory . '/' . $file)) {
                    unlink($directory . '/' . $file);
                }
            }
            rmdir($directory);
        }
    }

    public function testDeliberateShellAndWrappedScreenWait(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $pane = $server->newSession('screen', new ShellCommand("printf 'ready\\n'; exec cat -u"))->pane;
            self::assertStringContainsString('ready', $pane->waitForText('ready', Deadline::afterSeconds(3)));
            $long = str_repeat('abcdef', 20) . ' END';
            $pane->sendText($long);
            $pane->sendKeys(Key::Enter);
            self::assertStringContainsString($long, $pane->waitForText($long, Deadline::afterSeconds(3)));
            self::assertStringContainsString('END', $pane->capture());
            $zeroArgs = $pane->splitHorizontal(Program::argv('/bin/cat'));
            $zeroArgs->sendText('single');
            self::assertStringContainsString('single', $zeroArgs->waitForText('single', Deadline::afterSeconds(2)));
        } finally {
            $server->close();
        }
    }

    public function testDeadPaneWithRetainedScreenFailsTheWait(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $pane = $server->newSession('death', Program::argv('cat', '-u'))->pane;
            self::assertNotNull($server->socketPath);
            TmuxFixture::command($server->socketPath, 'set-option', '-w', '-t', $pane->id->value, 'remain-on-exit', 'on');
            $pane->sendText('last-visible-line');
            $pane->sendKeys(Key::Enter);
            $pane->waitForText('last-visible-line', Deadline::afterSeconds(2));
            $pane->sendKeys(Key::CtrlD);
            self::assertStringContainsString('last-visible-line', $pane->waitForText('last-visible-line', Deadline::afterSeconds(2)));
            $this->expectException(PaneDied::class);
            $pane->waitForText('never printed', Deadline::afterSeconds(2));
        } finally {
            $server->close();
        }
    }

    public function testBatchPreflightAndAttributedSuffix(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $server->newSession('batch', Program::argv('cat', '-u'));
            $receipts = $server->batch([
                ['set-option', '-g', '@value', 'first'],
                ['has-session', '-t', '$999999'],
                ['set-option', '-g', '@value', 'last'],
            ]);
            self::assertSame([BatchState::Completed, BatchState::Failed, BatchState::Unstarted], array_column($receipts, 'state'));
            self::assertSame("first\n", $server->raw(['show-options', '-gqv', '@value']));
            try {
                $server->batch([['set-option', '-g', '@value', 'bad'], ['unknown-command']]);
                self::fail('Unvalidated batch prefix was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertSame("first\n", $server->raw(['show-options', '-gqv', '@value']));
            }
            $this->expectException(UnsupportedFeature::class);
            $server->watchOutput();
        } finally {
            $server->close();
        }
    }

    private static function waitFile(string $path): string
    {
        $deadline = Deadline::afterSeconds(3);
        do {
            clearstatcache(true, $path);
            $result = @file_get_contents($path);
            if ($result !== false && $result !== '') {
                return $result;
            }
            $deadline->check();
            usleep(1000);
        } while (true);
    }
}
