<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\BatchState;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\PaneTarget;
use LibTmux\Server;
use LibTmux\Support\Capabilities;
use LibTmux\Support\TmuxVersion;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase
{
    public function testNamedBufferLifecycleAndPreflight(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $server->newSession('buffers', Program::argv('cat', '-u'));
            $release = $server->snapshot()->release;
            $server->raw(['set-buffer', '-b', 'sentinel', 'keep']);
            if (!TmuxVersion::atLeast($release, '3.4')) {
                foreach ([['delete-buffer', '-b', 'absent'], ['set-buffer', '-b', 'absent', '-n', 'renamed']] as $command) {
                    try {
                        $server->batch([['set-buffer', '-b', 'staged', 'temp'], $command]);
                        self::fail('Unqualified named buffer operation passed preflight.');
                    } catch (UnsupportedFeature) {
                        self::assertSame('keep', $server->raw(['show-buffer', '-b', 'sentinel']));
                    }
                }
                self::assertNotNull($server->socketPath);
                self::assertSame("sentinel\n", TmuxFixture::command($server->socketPath, 'list-buffers', '-F', '#{buffer_name}'));
            } else {
                $server->raw(['set-buffer', '-b', 'staged', 'bytes']);
                $server->raw(['set-buffer', '-b', 'staged', '-n', 'new']);
                self::assertSame('bytes', $server->raw(['show-buffer', '-b', 'new']));
                $server->raw(['delete-buffer', '-b', 'new']);
                try {
                    $server->raw(['delete-buffer', '-b', 'missing']);
                    self::fail('The missing named buffer was accepted.');
                } catch (CommandFailed) {
                    self::assertSame('keep', $server->raw(['show-buffer', '-b', 'sentinel']));
                }
            }
        } finally {
            $server->close();
        }
    }

    public function testShellOutputSplitAndBreakBoundaries(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $first = $server->newSession('boundary', Program::argv('cat', '-u'));
            $release = $server->snapshot()->release;
            if (in_array($release, ['3.3a', '3.4'], true)) {
                try {
                    $server->raw(['run-shell', 'printf hello']);
                    self::fail('Accepted unqualified shell output.');
                } catch (UnsupportedFeature) {
                    self::assertStringNotContainsString('hello', $first->pane->capture());
                }
            } else {
                self::assertSame("hello\n", $server->raw(['run-shell', 'printf hello']));
            }
            $second = $first->pane->splitHorizontal(Program::argv('cat', '-u'), percent: 25);
            $before = $server->snapshot();
            self::assertCount(2, $before->panes());
            $newPane = $before->panes()->filter(static fn($p): bool => $p->id->value === $second->id->value)->one();
            self::assertGreaterThanOrEqual(18, $newPane->width);
            self::assertLessThanOrEqual(21, $newPane->width);
            $break = ['break-pane', '-d', '-s', $second->id->value];
            if ($release === '3.7') {
                try {
                    $server->batch([['set-option', '-g', '@staged', 'yes'], $break]);
                    self::fail('Accepted break-pane on exact 3.7.');
                } catch (UnsupportedFeature) {
                    self::assertSame('', $server->raw(['show-options', '-gqv', '@staged']));
                    self::assertCount(1, $server->snapshot()->windows());
                }
            } else {
                $server->raw($break);
                $missing = $server->batch([['break-pane', '-d', '-s', '%999999'], ['set-option', '-g', '@after', 'yes']]);
                self::assertSame([BatchState::Failed, BatchState::Unstarted], array_column($missing, 'state'));
                self::assertInstanceOf(TargetGone::class, $missing[0]->error);
                self::assertSame('', $server->raw(['show-options', '-gqv', '@after']));
                self::assertCount(2, $server->snapshot()->windows());
            }
        } finally {
            $server->close();
        }
    }

    #[TestWith(['newSession'])]
    #[TestWith(['splitHorizontal'])]
    #[TestWith(['startProgram'])]
    public function testProgramArgumentsArriveUnchanged(string $api): void
    {
        $directory = TmuxFixture::privateDirectory();
        $receipt = $directory . '/argv';
        // A shell would split, expand and end a command at this name. tmux gives a lone argument to a shell.
        $solo = $directory . '/solo $HOME;';
        $arguments = ['two words', '$HOME', '', 'ends;'];
        file_put_contents($solo, "#!/bin/sh\nprintf '%s\\n' \"\$#\" \"\$0\" > \"\$0.argv\"\n");
        chmod($solo, 0o700);
        $record = 'file_put_contents($argv[1], serialize(array_slice($argv, 2)));';
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $end = Deadline::afterSeconds(10);
            $keep = $server->newSession('keep', Program::argv('/bin/cat', '-u'), $end);
            foreach ([
                [Program::argv(PHP_BINARY, '-r', $record, '--', $receipt, ...$arguments), $receipt, serialize($arguments)],
                [Program::argv($solo), $solo . '.argv', "0\n$solo\n"],
            ] as $index => [$program, $file, $expected]) {
                if ($api === 'startProgram') {
                    $job = $server->startProgram($program, $end);
                    $job->wait($end);
                    $job->close();
                } elseif ($api === 'newSession') {
                    $server->newSession("argv-$index", $program, $end);
                } else {
                    $keep->pane->splitHorizontal($program, deadline: $end);
                }
                $written = '';
                $settle = Deadline::afterSeconds(3);
                while ($written !== $expected && $settle->remainingSeconds() > 0.0) {
                    usleep(1_000);
                    $written = (string) @file_get_contents($file);
                }
                self::assertSame($expected, $written);
            }
        } finally {
            $server->close();
            foreach ([$receipt, $solo . '.argv', $solo] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }

    public function testAnOwnedProgramReportsItsEndAndIsRemovedAlone(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $pidFile = $directory . '/pid';
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $server->newSession('keep', Program::argv('/bin/cat', '-u'), $end);
            $panes = static fn(): string => TmuxFixture::command($socket, 'list-panes', '-a', '-F', '#{session_name}:#{pane_id}');
            self::assertSame("keep:%0\n", $panes());
            foreach ([['exit 7', 7, null], ['kill -TERM $$', null, 15]] as [$source, $exit, $signal]) {
                $job = $server->startProgram(Program::argv('/bin/sh', '-c', $source), $end);
                $pane = $job->pane->id->value;
                // The program ends before the job reads its status for the first time.
                while (TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_dead}') !== "1\n") {
                    $end->check();
                    usleep(1_000);
                }
                $result = $job->wait($end);
                self::assertSame([$exit, $signal], [$result->exitCode, $result->terminationSignal]);
                self::assertStringContainsString(":$pane\n", $panes());
                $job->close();
                self::assertSame("keep:%0\n", $panes());
                self::assertSame([], glob(dirname($socket) . '/job-*'));
            }
            $running = 'file_put_contents($argv[1], getmypid() . "\n"); echo "running\n"; sleep(60);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $running, '--', $pidFile), $end);
            $job->pane->waitForText('running', $end);
            $pid = trim((string) file_get_contents($pidFile));
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $pid);
            self::assertStringContainsString($running, (string) file_get_contents("/proc/$pid/cmdline"));
            $job->close();
            do {
                $end->check();
                usleep(1_000);
                $stat = @file_get_contents("/proc/$pid/stat");
            } while ($stat !== false && preg_match('/\) [ZX] /', $stat) !== 1);
            self::assertSame("keep:%0\n", $panes());
        } finally {
            $server->close();
            if (is_file($pidFile)) {
                unlink($pidFile);
            }
            rmdir($directory);
        }
    }

    public function testAProgramIsRefusedBelowTheFloorBeforeAPaneExists(): void
    {
        $native = new SymfonyCommandRunner();
        $daemon = new class {
            public ?string $release = null;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $daemon): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            if ($daemon->release === null) {
                return $reply;
            }
            // Each admission reply names the daemon's release after a random token.
            $stderr = (string) preg_replace('~\A(unknown command: libtmux-metadata-[0-9a-f]{32}-)[^/]+~', '${1}' . $daemon->release, $reply->stderr);
            return new CommandResult($reply->argv, $reply->exitCode, $reply->stdout, $stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $program = Program::argv('/bin/cat', '-u');
            $keep = $server->newSession('keep', $program, $end);
            $starts = [
                Server::class . '::newSession' => static fn() => $server->newSession('refused', $program, $end),
                PaneTarget::class . '::splitHorizontal' => static fn() => $keep->pane->splitHorizontal($program, deadline: $end),
                Server::class . '::startProgram' => static fn() => $server->startProgram($program, $end),
            ];
            $daemon->release = '3.3';
            foreach (['program-argv', 'program-owned'] as $id) {
                $claim = Capabilities::FEATURES[$id];
                self::assertSame(TmuxVersion::MINIMUM, $claim['since']);
                // Program::argv() sends nothing. Waiting for a job and closing it need a job, which no daemon below the floor provides.
                foreach (array_intersect_key($starts, array_flip($claim['apis'])) as $api => $start) {
                    try {
                        $start();
                        self::fail("$api started a program on a daemon below the floor.");
                    } catch (TransportFailure $refusal) {
                        self::assertInstanceOf($claim['error'], $refusal);
                        self::assertStringContainsString("found '3.3'", $refusal->getMessage());
                    }
                }
            }
            self::assertSame("keep:%0\n", TmuxFixture::command($socket, 'list-panes', '-a', '-F', '#{session_name}:#{pane_id}'));
            self::assertSame([], glob(dirname($socket) . '/job-*'));
        } finally {
            $daemon->release = null;
            $server->close();
        }
    }
}
