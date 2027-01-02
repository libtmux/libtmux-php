<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\PaneDied;
use LibTmux\Exception\ProgramClosed;
use LibTmux\Exception\ProgramStartFailed;
use LibTmux\Exception\ProgramStatusUnavailable;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\ProgramJob;
use LibTmux\ProgramResult;
use LibTmux\Server;
use LibTmux\Support\Capabilities;
use LibTmux\Support\TmuxVersion;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Key;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\ProcessScope;
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\ScopedCommandRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use LibTmux\Transport\Program;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Process\Process;

final class ProgramJobTest extends TestCase
{
    protected function setUp(): void
    {
        $release = TmuxFixture::release();
        if (!TmuxVersion::atLeast($release, Capabilities::FEATURES['program-owned']['since'])) {
            self::markTestSkipped("tmux $release does not support program-owned.");
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnExitAfterItsLineIsOnTheScreenRetainsStatusAndLine(bool $live): void
    {
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $end = Deadline::afterSeconds(5);
        $server = Server::createPrivate(TmuxFixture::executable(), $end, runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            // tmux can drop bytes still unread at the exit. The program exits once its line is on the screen.
            $script = 'echo "42\n"; while (!file_exists($argv[1])) { usleep(1000); } exit(23);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go), $end);
            try {
                $job->pane->waitForText('42', $end);
                touch($go);
                $result = $job->wait($end);
                self::assertSame(23, $result->exitCode);
                self::assertNull($result->terminationSignal);
                self::assertContains('42', $result->completeLines());
                self::assertFalse($result->clipped);
            } finally {
                $job->close();
            }
            self::assertSame($result, $job->wait($end));
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    public function testResultPreservesWideAndCombiningCellsAndNormalizesCarriageReturnAndInvalidUtf8(): void
    {
        $end = Deadline::afterSeconds(10);
        $server = Server::createPrivate(TmuxFixture::executable(), $end);
        try {
            $script = 'echo "cr1\rcr2\n"; echo "wide:漢字😀\n"; echo "comb:e\xCC\x81\n"; echo "bad:\xFF\xFE!\n"; fgets(STDIN); exit(0);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script), $end);
            $job->pane->waitForText('bad:', $end);
            $job->pane->sendKeys(Key::Enter, $end);
            $result = $job->wait($end);
            $job->close();
            self::assertSame(0, $result->exitCode);
            self::assertFalse($result->clipped);
            self::assertSame(
                ['cr2', 'wide:漢字😀', "comb:e\u{0301}", "bad:\u{FFFD}\u{FFFD}!"],
                array_slice($result->completeLines(), 0, 4),
            );
        } finally {
            $server->close();
        }
    }

    public function testWaitReturnsWhenTmuxHoldsThePaneOfACollectedProgramOpen(): void
    {
        $dir = TmuxFixture::privateDirectory();
        $seen = new class {
            /** @var list<string> */
            public array $order = [];
        };
        $native = new SymfonyCommandRunner();
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $seen): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            if (str_contains($argv[count($argv) - 2] ?? '', CommandEncoding::branch(['capture-pane']) . ' ')) {
                $seen->order[] = 'capture';
            } elseif (str_starts_with($reply->stdout, '0|7|')) {
                $seen->order[] = 'status';
            }
            return $reply;
        }));
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $daemon = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
            // 6000 bytes fit in the terminal's buffer and are more than tmux reads before it collects the program.
            $source = 'while (!file_exists($argv[1])) { usleep(1000); } echo str_repeat("x", 6000), "\nkept\n"; exit(7);';
            // The pane then stays open in most runs, and in the others tmux marks it dead.
            for ($run = 0; $run < 4; ++$run) {
                $go = "$dir/go-$run";
                $end = Deadline::afterSeconds(10);
                $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $source, '--', $go), $end);
                $pane = $job->pane->id->value;
                $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_pid}'));
                // A stopped daemon reads nothing, so the output is unread when it collects the program.
                (new Process(['/bin/kill', '-STOP', $daemon]))->mustRun();
                try {
                    touch($go);
                    do {
                        $end->check();
                        usleep(1_000);
                        $stat = @file_get_contents("/proc/$pid/stat");
                    } while ($stat !== false && preg_match('/\) Z /', $stat) !== 1);
                } finally {
                    (new Process(['/bin/kill', '-CONT', $daemon]))->mustRun();
                    unlink($go);
                }
                $from = count($seen->order);
                $result = $job->wait(Deadline::afterSeconds(5));
                self::assertSame([7, null], [$result->exitCode, $result->terminationSignal]);
                $first = array_slice($seen->order, $from, 2);
                if (($first[0] ?? '') === 'status') {
                    // Output can still arrive after the status, so one read does not show that the screen is final.
                    self::assertSame(['status', 'status'], $first);
                }
                if (TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_dead}') === "0\n") {
                    // tmux read every byte before it stopped looking at the pane.
                    self::assertContains('kept', $result->completeLines());
                    try {
                        $job->pane->sendText('late', $end);
                        self::fail('A collected program accepted input.');
                    } catch (PaneDied) {
                    }
                }
                $job->close();
            }
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            $server->close();
            rmdir($dir);
        }
    }


    public function testAProcessThatKeepsWritingCannotHoldTheStatusBack(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $running = $directory . '/running';
        touch($running);
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            // The writer has a session of its own, so the end of the program does not hang it up. It ends with its file or count.
            $source = '/usr/bin/setsid /bin/sh -c \'n=0; while [ -f "$1" ] && [ $n -lt 3000000 ]; do echo tick; n=$((n+1)); done\' sh "$1" & /bin/sleep 0.3; exit 7';
            for ($run = 0; $run < 3; ++$run) {
                $job = $server->startProgram(Program::argv('/bin/sh', '-c', $source, 'sh', $running), Deadline::afterSeconds(10));
                $result = $job->wait(Deadline::afterSeconds(15));
                self::assertSame([7, null], [$result->exitCode, $result->terminationSignal]);
                self::assertStringContainsString('tick', $result->visibleScreen);
                $job->close();
            }
        } finally {
            unlink($running);
            $server->close();
            rmdir($directory);
        }
    }

    public function testRowsBehindTheAlternateScreenAreReportedAsMissing(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $source = 'for ($row = 1; $row <= 30; ++$row) { echo "row$row\n"; } echo "\e[?1049h", "full screen\n"; usleep(200000); exit(7);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $source), Deadline::afterSeconds(10));
            $result = $job->wait(Deadline::afterSeconds(10));
            self::assertSame(7, $result->exitCode);
            self::assertNotContains('row30', $result->completeLines());
            self::assertTrue($result->clipped);
            self::assertFalse($result->firstLineComplete);
            $job->close();
        } finally {
            $server->close();
        }
    }

    #[TestWith(['lower', true])]
    #[TestWith(['lower and back', true])]
    #[TestWith(['higher', false])]
    public function testALowerWindowReportsThatRowsCanBeMissing(string $change, bool $clipped): void
    {
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $polls = new class {
            public int $count = 0;
            /** @var array<int, \Closure(): mixed> */
            public array $at = [];
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use ($polls): void {
            if ($polls->at !== [] && $name === 'display-message' && !$after) {
                ($polls->at[++$polls->count] ?? static fn() => null)();
            }
        }));
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            // A tool that repaints a block of status lines leaves the cursor at its top.
            $script = 'for ($task = 1; $task <= 20; ++$task) { echo "task$task\n"; } echo "\e[20A"; while (!file_exists($argv[1])) { usleep(1000); } exit(7);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go), $end);
            $job->pane->waitForText('task20', $end);
            $resize = static fn(int $rows): \Closure => static fn(): string => TmuxFixture::command($socket, 'resize-window', '-y', (string) $rows, '-t', $job->pane->id->value);
            if ($change === 'lower and back') {
                $polls->at = [2 => $resize(10), 4 => $resize(24), 6 => static fn(): bool => touch($go)];
            } else {
                $resize($change === 'lower' ? 10 : 40)();
                touch($go);
            }
            $result = $job->wait($end);
            self::assertSame(7, $result->exitCode);
            self::assertSame(!$clipped, in_array('task20', $result->completeLines(), true));
            self::assertSame($clipped, $result->clipped);
            // The rows went missing below the cursor, so the first one is still whole.
            self::assertContains('task1', $result->completeLines());
            $job->close();
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    /** @param float $limit Seconds that the wait has, or 0.0 to let the command of the pipe read in time. */
    #[TestWith([0.0])]
    #[TestWith([4.0])]
    public function testAWaitLeavesThePaneOpenForTheCommandOfAPipe(float $limit): void
    {
        $dir = TmuxFixture::privateDirectory();
        $server = Server::createPrivate(TmuxFixture::executable());
        $reader = null;
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(30);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'read line; seq 1 150000; sleep 0.3; exit 7'), $end);
            $pane = $job->pane->id->value;
            // The command starts to read late, and the output is larger than the pipe.
            TmuxFixture::command($socket, 'pipe-pane', '-t', $pane, "n=0; while [ ! -f $dir/go ] && [ \$n -lt 1500 ]; do sleep 0.02; n=\$((n+1)); done; cat > $dir/log; touch $dir/done");
            $job->pane->sendKeys(Key::Enter, $end);
            $job->pane->waitForText('150000', $end);
            if ($limit === 0.0) {
                $reader = new Process(['/bin/sh', '-c', 'sleep 2.5; touch "$1"', 'sh', "$dir/go"]);
                $reader->start();
            }
            $result = $job->wait($limit === 0.0 ? $end : Deadline::afterSeconds($limit));
            self::assertSame(7, $result->exitCode);
            self::assertContains('150000', $result->completeLines());
            self::assertSame($limit === 0.0, is_file("$dir/go"));
            $job->close();
            touch("$dir/go");
            while (!is_file("$dir/done")) {
                $end->check();
                usleep(5000);
            }
            self::assertSame($limit === 0.0, str_contains((string) file_get_contents("$dir/log"), "\n150000\r\n"));
        } finally {
            $reader?->wait();
            touch("$dir/go");
            $server->close();
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }

    public function testAKnownExitComesBackBesideAPipeAndASlowHook(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(20);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'read line; seq 1 20000; sleep 0.3; exit 7'), $end);
            $pane = $job->pane->id->value;
            // The command never reads, and every look at the status takes as long as the hook.
            TmuxFixture::command($socket, 'pipe-pane', '-t', $pane, 'exec /bin/sleep 20');
            $job->pane->sendKeys(Key::Enter, $end);
            $job->pane->waitForText('20000', $end);
            TmuxFixture::command($socket, 'set-hook', '-g', 'after-display-message', "run-shell 'sleep 0.8'");
            $limit = Deadline::afterSeconds(4);
            $result = $job->wait($limit);
            self::assertSame(7, $result->exitCode);
            self::assertContains('20000', $result->completeLines());
            self::assertGreaterThan(0.0, $limit->remainingSeconds());
            TmuxFixture::command($socket, 'set-hook', '-gu', 'after-display-message');
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testAKnownExitComesBackBeforeAShortDeadline(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(20);
            // The process that the program leaves behind writes without a pause, so the screen never stops changing.
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', '/usr/bin/timeout -s KILL 15 /usr/bin/yes tick & /bin/sleep 0.3; exit 7'), $end);
            while (TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{pane_dead_status}') !== "7\n") {
                $end->check();
                usleep(5000);
            }
            $result = $job->wait(Deadline::afterSeconds(0.8));
            self::assertSame(7, $result->exitCode);
            self::assertTrue($result->clipped);
            TmuxFixture::command($socket, 'respawn-pane', '-k', '-t', $job->pane->id->value, '/bin/sleep 600');
            try {
                $job->wait($end);
                self::fail('A wait returned a result for a pane that was replaced.');
            } catch (StaleReference) {
            }
            // Once the job has said so, a wait without time does not fall back to the result that it read before.
            $this->expectException(TimedOut::class);
            $job->wait(Deadline::afterSeconds(0));
        } finally {
            $server->close();
        }
    }

    public function testAScreenThatIsNotFinalSaysSoAndTheNextWaitReadsItAgain(): void
    {
        $resize = new class {
            public ?\Closure $next = null;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $command, bool $after) use ($resize): void {
            if ($command === 'display-message' && !$after) {
                $resize->next?->__invoke();
            }
        }));
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $code = 'fgets(STDIN); echo str_repeat("\e[2;1H" . str_repeat(" ", 70), 1500), "\e[1;1Houtput\n"; exit(7);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $code), Deadline::afterSeconds(10));
            $pane = $job->pane->id->value;
            // Hold the pane open past exit without waiting for a child that writes over "output".
            TmuxFixture::command($socket, 'pipe-pane', '-t', $pane, 'exec /bin/sleep 1.5');
            $job->pane->sendKeys(Key::Enter, Deadline::afterSeconds(10));
            while (TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_dead_status}') !== "7\n") {
                usleep(5000);
            }
            $rows = 24;
            $resize->next = static function () use (&$rows, $socket, $pane): void {
                TmuxFixture::command($socket, 'resize-window', '-y', (string) ++$rows, '-t', $pane);
            };
            $early = $job->wait(Deadline::afterSeconds(0.8));
            self::assertSame(7, $early->exitCode);
            self::assertTrue($early->clipped);
            $resize->next = null;
            $result = $job->wait(Deadline::afterSeconds(10));
            self::assertSame([7, 'output'], [$result->exitCode, $result->completeLines()[0] ?? null]);
            self::assertFalse($result->clipped);
            self::assertSame($result, $job->wait(Deadline::afterSeconds(0)));
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testAWaitWithoutTimeForTheScreenReturnsTheExitAndTheNextWaitTheScreen(): void
    {
        $slow = new class {
            public float $seconds = 0.0;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $command, bool $after) use ($slow): void {
            if ($command === 'capture-pane' && !$after) {
                usleep((int) ($slow->seconds * 1_000_000));
            }
        }));
        try {
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo output; kill -TERM $$'), Deadline::afterSeconds(10));
            $slow->seconds = 1.1;
            usleep(300_000);
            $known = $job->wait(Deadline::afterSeconds(1));
            self::assertSame([null, 15], [$known->exitCode, $known->terminationSignal]);
            self::assertSame([], $known->completeLines());
            self::assertTrue($known->clipped);
            $slow->seconds = 0.0;
            $result = $job->wait(Deadline::afterSeconds(10));
            self::assertSame([null, 15], [$result->exitCode, $result->terminationSignal]);
            self::assertSame('output', $result->completeLines()[0] ?? null);
            self::assertFalse($result->clipped);
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testTheHistoryEndsWhereTheScreenBeginsWhileAProcessRepaints(): void
    {
        $dir = TmuxFixture::privateDirectory();
        $running = $dir . '/running';
        touch($running);
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            // The process repaints two rows with texts of other lengths, and leaves the cursor in the same place each time.
            $repaint = '$text = ["short", str_repeat("long ", 12)]; for ($n = 0; is_file($argv[1]) && $n < 3000000; ++$n) { echo "\e[2A\e[2K", $text[$n % 2], "\n\e[2K", $text[intdiv($n, 2) % 2], "\n"; }';
            $source = 'n=10; while [ $n -lt 60 ]; do echo "line $n"; n=$((n+1)); done; echo; echo; /usr/bin/setsid "$1" -n -r "$2" -- "$3" & /bin/sleep 0.3; exit 7';
            for ($run = 0; $run < 5; ++$run) {
                $job = $server->startProgram(Program::argv('/bin/sh', '-c', $source, 'sh', PHP_BINARY, $repaint, $running), Deadline::afterSeconds(10));
                $result = $job->wait(Deadline::afterSeconds(15));
                self::assertSame(7, $result->exitCode);
                $screen = explode("\n", $result->visibleScreen);
                self::assertSame('', array_pop($screen));
                self::assertCount(24, $screen);
                $rows = [...$result->history, ...$screen];
                self::assertSame(array_map(static fn(int $n): string => "line $n", range(10, 59)), array_slice($rows, 0, 50));
                self::assertCount(53, $rows);
                self::assertFalse($result->clipped);
                $job->close();
            }
        } finally {
            unlink($running);
            $server->close();
            rmdir($dir);
        }
    }

    public function testASeventhJobIsRefusedBeforeAnythingIsCreated(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new RevoltRunner());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $jobs = $refused = [];
            $starts = [];
            for ($start = 0; $start < 9; ++$start) {
                $starts[] = self::later(0, static fn(): ProgramJob => $server->startProgram(Program::argv('/bin/sh', '-c', 'exit 7'), Deadline::afterSeconds(20)));
            }
            foreach ($starts as $start) {
                try {
                    $job = $start();
                    self::assertInstanceOf(ProgramJob::class, $job);
                    $jobs[] = $job;
                } catch (TransportFailure $failure) {
                    $refused[] = $failure;
                }
            }
            self::assertCount(6, $jobs);
            self::assertCount(3, $refused);
            foreach ($refused as $failure) {
                self::assertNotInstanceOf(ProgramStartFailed::class, $failure);
                self::assertSame(DispatchState::NotStarted, $failure->dispatch);
            }
            self::assertSame(6, $server->snapshot()->sessions()->count());
            self::assertCount(6, glob(dirname($socket) . '/job-*') ?: []);
            // The end of a program does not give its place back. Closing its job does.
            self::assertSame(7, $jobs[0]->wait(Deadline::afterSeconds(10))->exitCode);
            try {
                $server->startProgram(Program::argv('/bin/true'));
                self::fail('A seventh job was started.');
            } catch (TransportFailure $failure) {
                self::assertNotInstanceOf(ProgramStartFailed::class, $failure);
            }
            $jobs[0]->close();
            $jobs[0] = $server->startProgram(Program::argv('/bin/sh', '-c', 'exit 8'), Deadline::afterSeconds(10));
            self::assertSame(8, $jobs[0]->wait(Deadline::afterSeconds(10))->exitCode);
            array_map(static fn(ProgramJob $job) => $job->close(), $jobs);
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            $server->close();
        }
    }

    public function testTheManifestListsEveryCommandAndFlagAProgramRunSends(): void
    {
        $sent = new class {
            public bool $recording = false;
            public string $directory = '';
            /** @var array<string, list<string>> */
            public array $flags = [];
        };
        $native = new SymfonyCommandRunner();
        $runner = new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $sent): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            // A command reaches tmux as the encoded branch of its admission guard.
            $branch = $argv[count($argv) - 2] ?? '';
            if (!$sent->recording || preg_match('/\A"(?:\\\\[0-7]{3})+"(?: (?:; )?"(?:\\\\[0-7]{3})*")*\z/', $branch) !== 1) {
                return $reply;
            }
            $command = '';
            foreach (explode(' ; ', $branch) as $encoded) {
                $words = array_map(stripcslashes(...), explode('" "', substr($encoded, 1, -1)));
                $command = array_shift($words);
                $sent->flags[$command] ??= [];
                foreach ($words as $word) {
                    if ($word === '--') {
                        break;
                    }
                    if (preg_match('/\A-[A-Za-z]+\z/', $word) === 1) {
                        foreach (str_split(substr($word, 1)) as $flag) {
                            $sent->flags[$command][] = '-' . $flag;
                        }
                    }
                }
            }
            // Losing a reply after the program is released sends the start through recovery.
            if ($command === 'display-message' && $sent->directory !== '' && glob($sent->directory . '/job-*/go') !== []) {
                $sent->directory = '';
                throw new TransportFailure('Injected loss of the client response.', DispatchState::Started);
            }
            return $reply;
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $end = Deadline::afterSeconds(10);
            $sent->directory = dirname((string) $server->socketPath);
            $sent->recording = true;
            try {
                $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; read line; exit 3'), $end);
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                $job = $failure->recover($end);
            }
            $sent->recording = false;
            self::assertNotNull($job);
            $job->pane->waitForText('out', $end);
            $job->pane->sendKeys(Key::Enter, $end);
            $sent->recording = true;
            self::assertSame(3, $job->wait($end)->exitCode);
            $job->close();
        } finally {
            $server->close();
        }
        $listed = array_column(Capabilities::FEATURES['program-owned']['commands'], 'flags', 'command');
        foreach (['new-session', 'respawn-pane', 'list-sessions', 'list-panes', 'capture-pane', 'kill-session'] as $command) {
            self::assertArrayHasKey($command, $sent->flags, "The run sent no $command.");
        }
        foreach ($sent->flags as $command => $flags) {
            self::assertArrayHasKey($command, $listed, "program-owned does not list $command.");
            self::assertSame([], array_values(array_diff(array_unique($flags), $listed[$command])), "program-owned lacks flags of $command.");
        }
    }

    #[TestWith([2000])]
    #[TestWith([5000])]
    public function testAProgramTooLongForOneCommandIsRefusedAndLeavesNothing(int $bytes): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            // At 2000 bytes the launcher fits one command and the command with its admission guards does not.
            try {
                $server->startProgram(Program::argv('/bin/true', str_repeat('a', $bytes)), $end);
                self::fail('An oversized program started.');
            } catch (\LengthException $refusal) {
                self::assertStringContainsString('size limit', $refusal->getMessage());
            }
            self::assertSame(0, $server->snapshot()->sessions()->count());
            self::assertSame([], glob(dirname($socket) . '/job-*'));
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', 'echo strlen($argv[1]), "\n"; fgets(STDIN);', '--', str_repeat('a', 1000)), $end);
            $job->pane->waitForText('1000', $end);
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testAWaitPollsALongProgramLessOften(): void
    {
        $polls = new class {
            public int $count = 0;
        };
        $runner = self::intercept(static function (string $command, bool $after) use ($polls): void {
            $polls->count += (int) ($command === 'display-message' && !$after);
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $job = $server->startProgram(Program::argv('/bin/cat'), Deadline::afterSeconds(10));
            $polls->count = 0;
            try {
                $job->wait(Deadline::afterSeconds(1));
                self::fail('The program ended without input.');
            } catch (TimedOut) {
            }
            // The pauses grow from 10 ms by half to 100 ms, so one second holds at most 14 polls.
            self::assertGreaterThan(1, $polls->count);
            self::assertLessThanOrEqual(16, $polls->count);
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testTheResultHoldsOnlyRowsTheProgramWrote(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; read line; exit 3'), $end);
            $job->pane->waitForText('out', $end);
            $job->pane->sendKeys(Key::Enter, $end);
            $result = $job->wait($end);
            self::assertSame(3, $result->exitCode);
            // By default tmux scrolls a dead pane by one row and draws "Pane is dead (status 3, ...)" on the last one.
            self::assertSame([], $result->history);
            self::assertSame(['out'], array_values(array_filter(explode("\n", $result->visibleScreen), static fn(string $row): bool => trim($row) !== '')));
            $job->close();
        } finally {
            $server->close();
        }
    }

    #[TestWith(['kill-pane'])]
    #[TestWith(['kill-session'])]
    public function testCloseSettlesWhenThePaneIsAlreadyGone(string $removal): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $server->newSession('keep');
            $job = $server->startProgram(Program::argv('/bin/cat'), Deadline::afterSeconds(10));
            $state = glob(dirname($socket) . '/job-*');
            self::assertIsArray($state);
            self::assertCount(1, $state);
            TmuxFixture::command($socket, $removal, '-t', $job->pane->id->value);
            try {
                $job->wait(Deadline::afterSeconds(2));
                self::fail('A removed pane supplied a result.');
            } catch (TargetGone) {
            }
            $job->close();
            self::assertDirectoryDoesNotExist($state[0]);
            $job->close();
            self::assertSame("keep\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
        } finally {
            $server->close();
        }
    }

    public function testCloseCanBeRepeatedAfterTmuxDidNotAnswerInTime(): void
    {
        $late = new class {
            public bool $next = true;
        };
        $runner = self::intercept(static function (string $command, bool $after) use ($late): void {
            if ($command === 'kill-session' && !$after && $late->next) {
                $late->next = false;
                throw new TimedOut('The operation exceeded its deadline.', DispatchState::NotStarted);
            }
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $job = $server->startProgram(Program::argv('/bin/cat'), Deadline::afterSeconds(10));
            $session = TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}');
            try {
                $job->close();
                self::fail('The first close hid its timeout.');
            } catch (TimedOut) {
                self::assertSame($session, TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
            }
            $job->close();
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            $server->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAGuardThatTmuxCutsShortDoesNotLoseTheJob(bool $refusalToo): void
    {
        $cut = new class {
            public string $command = '';
        };
        $native = new SymfonyCommandRunner();
        $runner = new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($cut, $native, $refusalToo): CommandResult {
            if ($cut->command !== '' && str_starts_with($argv[count($argv) - 2] ?? '', CommandEncoding::branch([$cut->command]) . ' ')) {
                // tmux expands a guard to nothing once the expansion has taken 100 ms.
                [$branch, $refusal] = array_slice($argv, -2);
                if ($refusalToo) {
                    // The refusal asks for the pane again. Cut short as well, it reports that the pane is gone.
                    $words = explode(' ', $refusal);
                    $words[4] = CommandEncoding::branch(['']);
                    $refusal = implode(' ', $words);
                }
                $argv = [...array_slice($argv, 0, -3), '', $branch, $refusal];
                $cut->command = '';
            }
            return $native->run($argv, $end, $env, $stdin, $cancelled, $output);
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $end = Deadline::afterSeconds(10);
            $cut->command = 'respawn-pane';
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'read line; echo "got $line"; read line; exit 7'), $end);
            self::assertSame('', $cut->command);
            $cut->command = 'send-keys';
            $job->pane->sendText("once\n", $end);
            self::assertSame('', $cut->command);
            $job->pane->waitForText('got once', $end);
            $job->pane->sendKeys(Key::Enter, $end);
            $cut->command = 'display-message';
            self::assertSame(7, $job->wait($end)->exitCode);
            self::assertSame('', $cut->command);
            $cut->command = 'kill-session';
            $job->close();
            self::assertSame('', $cut->command);
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            $server->close();
        }
    }

    #[TestWith(['kill-server'])]
    #[TestWith(['SIGKILL'])]
    public function testCloseEndsTheProgramOfADaemonThatIsGone(string $stop): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        $pid = null;
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', "trap '' HUP; echo ready; exec /bin/sleep 600"), $end);
            $job->pane->waitForText('ready', $end);
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{pane_pid}'));
            $state = glob(dirname($socket) . '/job-*');
            self::assertIsArray($state);
            self::assertCount(1, $state);
            if ($stop === 'SIGKILL') {
                (new Process(['/bin/kill', '-KILL', trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'))]))->mustRun();
            } else {
                TmuxFixture::command($socket, 'kill-server');
            }
            for ($tries = 0; $tries < 400 && (new Process([TmuxFixture::executable(), '-N', '-S', $socket, 'list-sessions']))->run() === 0; $tries++) {
                usleep(5_000);
            }
            $job->close();
            self::assertStringNotContainsString("sleep\x00600", (string) @file_get_contents("/proc/$pid/cmdline"), "Process $pid outlived the close.");
            self::assertDirectoryDoesNotExist($state[0]);
            $job->close();
        } finally {
            try {
                $server->close();
            } finally {
                if ($pid !== null && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), "sleep\x00600")) {
                    (new Process(['/bin/kill', '-KILL', $pid]))->run();
                }
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testACloseThatFailedLeavesTheProgramForTheServerToEnd(bool $stale): void
    {
        $failing = new class {
            public bool $next = true;
        };
        $failing->next = !$stale;
        $runner = self::intercept(static function (string $command, bool $after) use ($failing): void {
            if ($command === 'kill-session' && !$after && $failing->next) {
                $failing->next = false;
                throw new CommandFailed('The tmux command failed with status 1.', 1, '', "not this time\n");
            }
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        $pid = null;
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', "trap '' HUP; echo ready; exec /bin/sleep 600"), $end);
            $job->pane->waitForText('ready', $end);
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{pane_pid}'));
            if ($stale) {
                // The session now holds a window this job did not create.
                TmuxFixture::command($socket, 'new-window', '-d', '-t', 'libtmux-job-', '--', '/bin/cat');
            }
            foreach ($stale ? [1, 2] : [1] as $ignored) {
                try {
                    $job->close();
                    self::fail('The close hid its failure.');
                } catch (TransportFailure $failure) {
                    self::assertInstanceOf($stale ? StaleReference::class : CommandFailed::class, $failure);
                    self::assertStringContainsString("sleep\x00600", (string) @file_get_contents("/proc/$pid/cmdline"));
                }
            }
            // The server still knows the program it has to end.
            $server->close();
            self::assertStringNotContainsString("sleep\x00600", (string) @file_get_contents("/proc/$pid/cmdline"), "Process $pid outlived the server.");
        } finally {
            try {
                $server->close();
            } finally {
                if ($pid !== null && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), "sleep\x00600")) {
                    (new Process(['/bin/kill', '-KILL', $pid]))->run();
                }
            }
        }
    }

    public function testCloseEndsAProgramThatIgnoresTheHangUpAndClosedItsTerminal(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $written = $directory . '/pid';
        $server = Server::createPrivate(TmuxFixture::executable());
        $pid = '';
        $runs = static fn(string $pid): bool => $pid !== '' && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), $written);
        try {
            $end = Deadline::afterSeconds(10);
            // The program reports its own process ID, because tmux 3.8 prints none once a pane's terminal is closed.
            // The shell stays the program: some builds of sleep open closed standard descriptors again.
            $source = "trap '' HUP; exec 0<&- 1>&- 2>&-; echo $$ > \"$1\"; n=0; while [ \$n -lt 300 ]; do n=\$((n+1)); /bin/sleep 0.2; done";
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', $source, 'sh', $written), $end);
            do {
                $end->check();
                usleep(5000);
                $pid = trim((string) @file_get_contents($written));
            } while ($pid === '' || glob("/proc/$pid/fd/[012]") !== []);
            self::assertTrue($runs($pid));
            $job->close();
            self::assertFalse($runs($pid), "Process $pid outlived the close.");
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            try {
                $server->close();
            } finally {
                if ($runs($pid)) {
                    (new Process(['/bin/kill', '-KILL', $pid]))->run();
                }
                @unlink($written);
                rmdir($directory);
            }
        }
    }

    #[TestWith(['HUP', false])]
    #[TestWith(['HUP TERM', false])]
    #[TestWith(['HUP', true])]
    public function testCloseEndsAProgramThatIgnoresTheHangUp(string $ignored, bool $closeServerOnly): void
    {
        $started = static function (string $pid): ?string {
            $stat = @file_get_contents("/proc/$pid/stat");
            $fields = is_string($stat) ? explode(' ', substr($stat, (int) strrpos($stat, ') ') + 2)) : [];
            return isset($fields[19]) && $fields[0] !== 'Z' ? $fields[19] : null;
        };
        $server = Server::createPrivate(TmuxFixture::executable());
        $pid = $birth = null;
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            // The exec keeps the process ID and the ignored signals, and leaves no child behind.
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', "trap '' $ignored; echo ready; exec /bin/sleep 600"), $end);
            $job->pane->waitForText('ready', $end);
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{pane_pid}'));
            $birth = $started($pid);
            self::assertNotNull($birth);
            if ($closeServerOnly) {
                $server->close();
            } else {
                $job->close();
                self::assertSame(0, $server->snapshot()->sessions()->count());
            }
            self::assertNotSame($birth, $started($pid), "Process $pid outlived the close.");
        } finally {
            try {
                $server->close();
            } finally {
                if ($pid !== null && $birth !== null && $started($pid) === $birth) {
                    (new Process(['/bin/kill', '-KILL', $pid]))->run();
                }
            }
        }
    }

    public function testCloseSignalsOnlyTheProcessCheckedAtLaunch(): void
    {
        $bystander = new Process(['/bin/sleep', '600']);
        $bystander->start();
        $server = Server::createPrivate(TmuxFixture::executable());
        $pid = null;
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', "trap '' HUP; echo ready; exec /bin/sleep 600"), $end);
            $job->pane->waitForText('ready', $end);
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{pane_pid}'));
            // The recorded start time, session and terminal describe the job's program, not this process.
            $execution = (new \ReflectionProperty($job, 'execution'))->getValue($job);
            self::assertIsObject($execution);
            (new \ReflectionProperty($execution, 'pid'))->setValue($execution, (string) $bystander->getPid());
            $job->close();
            self::assertTrue($bystander->isRunning());
        } finally {
            try {
                $server->close();
            } finally {
                $bystander->stop(0);
                // The job no longer names its program, so this test ends it.
                if ($pid !== null && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), "sleep\x00600")) {
                    (new Process(['/bin/kill', '-KILL', $pid]))->run();
                }
            }
        }
    }

    #[TestWith(['start time'])]
    #[TestWith(['session'])]
    #[TestWith(['terminal'])]
    public function testOneDifferentFactOfTheLaunchKeepsACloseFromSignalling(string $different): void
    {
        $started = static function (string $pid): ?string {
            $stat = @file_get_contents("/proc/$pid/stat");
            $fields = is_string($stat) ? explode(' ', substr($stat, (int) strrpos($stat, ') ') + 2)) : [];
            return isset($fields[19]) && $fields[0] !== 'Z' ? $fields[19] : null;
        };
        $server = Server::createPrivate(TmuxFixture::executable());
        $left = [];
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $other = $server->newSession('other', Program::argv('/bin/cat', '-u'));
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', "trap '' HUP; /bin/sleep 600 & echo \"child $!.\"; wait"), $end);
            $job->pane->waitForText('.', $end);
            if (preg_match('/child ([0-9]+)\./', $job->pane->capture(), $child) !== 1) {
                self::fail('The program did not name its child.');
            }
            $processOf = static fn(string $pane): string => trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_pid}'));
            $left = [$processOf($job->pane->id->value), $child[1]];
            // The child shares the program's terminal, and the other pane's process leads a session on another one.
            $target = match ($different) {
                'start time' => $left[0],
                'session' => $child[1],
                default => $processOf($other->pane->id->value),
            };
            $birth = $started($target);
            self::assertNotNull($birth);
            $execution = (new \ReflectionProperty($job, 'execution'))->getValue($job);
            self::assertIsObject($execution);
            (new \ReflectionProperty($execution, 'pid'))->setValue($execution, $target);
            (new \ReflectionProperty($execution, 'started'))->setValue($execution, $different === 'start time' ? '1' : $birth);
            $job->close();
            self::assertSame($birth, $started($target), "Process $target was signalled.");
        } finally {
            try {
                $server->close();
            } finally {
                // The job no longer names its program, so this test ends it.
                foreach ($left as $pid) {
                    if (str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'sleep')) {
                        (new Process(['/bin/kill', '-KILL', $pid]))->run();
                    }
                }
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExactArgvStatusAndSignal(bool $live): void
    {
        $dir = TmuxFixture::privateDirectory();
        $file = $dir . '/never-executable';
        file_put_contents($file, 'inert fixture');
        chmod($file, 0o600);
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            $end = Deadline::afterSeconds(10);
            foreach ([[$dir . '/missing', 127], [$file, 126]] as [$executable, $expected]) {
                $failure = $s->startProgram(Program::argv($executable, 'x'), $end);
                self::assertSame($expected, $failure->wait($end)->exitCode);
                $failure->close();
                self::assertFileDoesNotExist($dir . '/ran');
                $arguments = ['', '--', '-x', 'a=b', "a\xff b", "#{pane_id}", "\r\n"];
                $subject = 'file_put_contents($argv[1], serialize(array_slice($argv, 3))); exit((int) $argv[2]);';
                $real = $s->startProgram(Program::argv(PHP_BINARY, '-r', $subject, '--', $dir . '/ran', (string) $expected, ...$arguments), $end);
                self::assertSame($expected, $real->wait($end)->exitCode);
                self::assertSame(serialize($arguments), file_get_contents($dir . '/ran'));
                $real->close();
                unlink($dir . '/ran');
            }
            foreach ([[Program::argv('/bin/sh', '-c', 'exit 143'), 143, null], [Program::argv('/bin/sh', '-c', 'kill -TERM $$'), null, 15]] as [$program, $exit, $signal]) {
                $job = $s->startProgram($program, $end);
                $result = $job->wait($end);
                self::assertSame($exit, $result->exitCode);
                self::assertSame($signal, $result->terminationSignal);
                $job->close();
            }
        } finally {
            $s->close();
            if (file_exists($dir . '/ran')) {
                unlink($dir . '/ran');
            }
            unlink($file);
            rmdir($dir);
        }
    }

    public function testWaitRejectsMalformedNativeNumbersAndCanRetry(): void
    {
        $native = new SymfonyCommandRunner();
        $status = new class {
            /** @var array<int, string> */
            public array $fields = [];
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $status): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            if ($status->fields === [] || !str_starts_with($reply->stdout, '1|23||')) {
                return $reply;
            }
            $fields = array_replace(explode('|', $reply->stdout), $status->fields);
            return new CommandResult($reply->argv, $reply->exitCode, implode('|', $fields), $reply->stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $end = Deadline::afterSeconds(5);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'exit 23'), $end);
            foreach ([[1 => '+23'], [1 => ' 23'], [1 => '-1'], [1 => '256'], [3 => (string) PHP_INT_MAX . '0']] as $change) {
                $status->fields = $change;
                try {
                    $job->wait($end);
                    self::fail('The job accepted a malformed native number.');
                } catch (ProgramStatusUnavailable $failure) {
                    self::assertStringContainsString('tmux reported an invalid', $failure->getMessage());
                }
            }
            $status->fields = [];
            self::assertSame(23, $job->wait($end)->exitCode);
            $job->close();
        } finally {
            $server->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAStatusThatTmuxCutsShortIsReadAgain(bool $open): void
    {
        $dir = TmuxFixture::privateDirectory();
        $running = $dir . '/running';
        touch($running);
        $native = new SymfonyCommandRunner();
        $read = new class {
            public int $polls = 0;
            public int $captures = 0;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $read): CommandResult {
            $receive = $output->onStdout;
            if ($receive === null || !str_contains($argv[count($argv) - 2] ?? '', CommandEncoding::branch(['capture-pane', '-p', '-F']) . ' ')) {
                $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
                // tmux prints a row up to the field that took over 100 ms. Cut every second status.
                if (preg_match('/\A[01]\|7\|/', $reply->stdout) !== 1 || ++$read->polls % 2 === 0) {
                    return $reply;
                }
                return new CommandResult($reply->argv, $reply->exitCode, substr($reply->stdout, 0, 4) . "\n", $reply->stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
            }
            $text = '';
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, new OutputPolicy($output->stdoutLimit, $output->stderrLimit, 0, static function (string $chunk) use (&$text): void {
                $text .= $chunk;
            }));
            $receive(++$read->captures % 2 === 1 ? (string) preg_replace('/\A(.{4}).*/', '$1', $text) : $text);
            return $reply;
        }));
        try {
            $end = Deadline::afterSeconds(15);
            $writer = '/usr/bin/setsid /bin/sh -c \'n=0; while [ -f "$1" ] && [ $n -lt 3000000 ]; do echo tick; n=$((n+1)); done\' sh "$1" & /bin/sleep 0.3; ';
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', ($open ? $writer : 'echo out; ') . 'exit 7', 'sh', $running), $end);
            $result = $job->wait($end);
            self::assertSame(7, $result->exitCode);
            self::assertContains($open ? 'tick' : 'out', $result->completeLines());
            self::assertSame(2, $read->captures);
            $job->close();
        } finally {
            unlink($running);
            $server->close();
            rmdir($dir);
        }
    }

    public function testADeadPaneWithoutAStatusIsReadAgain(): void
    {
        $native = new SymfonyCommandRunner();
        $read = new class {
            public int $left = 1;
        };
        // tmux can mark a pane dead before it has collected the program.
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $read): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            if (preg_match('/\A[01]\|7\|/', $reply->stdout) !== 1 || $read->left === 0) {
                return $reply;
            }
            --$read->left;
            return new CommandResult($reply->argv, $reply->exitCode, '1||' . substr($reply->stdout, 4), $reply->stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
        }));
        try {
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; exit 7'), $end);
            self::assertSame(7, $job->wait($end)->exitCode);
            self::assertSame(0, $read->left);
            $job->close();
            $read->left = 2;
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; exit 7'), $end);
            try {
                $job->wait($end);
                self::fail('A dead pane without a status supplied a result.');
            } catch (ProgramStatusUnavailable $failure) {
                self::assertStringContainsString('dead pane', $failure->getMessage());
            }
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testACaptureThatDoesNotFitItsStatusIsReadAgain(): void
    {
        $race = new class {
            public ?string $socket = null;
            public string $pane = '';
            public int $captures = 0;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use ($race): void {
            if ($name !== 'capture-pane' || $race->socket === null) {
                return;
            }
            // A hook of another client runs between the status and the capture of one reply. It deletes 14 rows of the screen.
            if (!$after && ++$race->captures === 1) {
                TmuxFixture::command($race->socket, 'set-hook', '-g', 'after-display-message', "resize-window -t $race->pane -y 10");
            } elseif ($after) {
                TmuxFixture::command($race->socket, 'set-hook', '-gu', 'after-display-message');
            }
        }));
        try {
            $end = Deadline::afterSeconds(10);
            $script = 'for ($task = 1; $task <= 20; ++$task) { echo "task$task\n"; } echo "\e[20A"; usleep(300000); exit(7);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script), $end);
            $race->pane = $job->pane->id->value;
            $race->socket = $server->socketPath;
            $result = $job->wait($end);
            self::assertSame(2, $race->captures);
            self::assertNotContains('task20', $result->completeLines());
            self::assertTrue($result->clipped);
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testAScreenIsReadOnlyWithRoomForIt(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new RevoltRunner());
        $other = new RevoltRunner();
        try {
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; exit 7'), $end);
            $other->processes->reserveBytes(33_000_000);
            try {
                $job->wait($end);
                self::fail('A screen was read without room for it.');
            } catch (OutputLimitExceeded) {
            } finally {
                $other->processes->releaseBytes(33_000_000);
            }
            self::assertSame(7, $job->wait($end)->exitCode);
            $job->close();
        } finally {
            $other->processes->close();
            $server->close();
        }
    }

    public function testAnOpenPaneThatStillChangesAtTheCaptureIsReadAgain(): void
    {
        $native = new SymfonyCommandRunner();
        $read = new class {
            public int $captures = 0;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $read): CommandResult {
            $receive = $output->onStdout;
            // Report the pane as open in every status, and another cursor row with the first capture.
            if ($receive === null || !str_contains($argv[count($argv) - 2] ?? '', CommandEncoding::branch(['capture-pane', '-p', '-F']) . ' ')) {
                $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
                return new CommandResult($reply->argv, $reply->exitCode, (string) preg_replace('/\A1\|7\|/', '0|7|', $reply->stdout), $reply->stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
            }
            $text = '';
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, new OutputPolicy($output->stdoutLimit, $output->stderrLimit, 0, static function (string $chunk) use (&$text): void {
                $text .= $chunk;
            }));
            $text = (string) preg_replace('/\A1\|7\|/', '0|7|', $text);
            $receive(++$read->captures === 1 ? (string) preg_replace('/\A((?:[^|\n]*\|){11})[0-9]+/', '${1}99', $text) : $text);
            return $reply;
        }));
        try {
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; exit 7'));
            $result = $job->wait(Deadline::afterSeconds(10));
            self::assertSame(7, $result->exitCode);
            self::assertContains('out', $result->completeLines());
            self::assertSame(2, $read->captures);
            $job->close();
        } finally {
            $server->close();
        }
    }

    public function testInputIsRefusedIfTheProgramExitsBeforeTheNativeSend(): void
    {
        $race = new class {
            public ?\Closure $release = null;
        };
        $runner = self::intercept(static function (string $name, bool $after) use ($race): void {
            if ($name === 'send-keys' && !$after && $race->release !== null) {
                ($race->release)();
                $race->release = null;
            }
        });
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(5);
            $script = 'echo "READY\n"; while (!file_exists($argv[1])) { usleep(1000); } echo "DONE\n"; exit(23);';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go), $end);
            $job->pane->waitForText('READY', $end);
            $race->release = static function () use ($go, $socket, $job, $end): void {
                touch($go);
                while (TmuxFixture::command($socket, 'display-message', '-p', '-t', (string) $job->pane->id, '#{pane_dead}') !== "1\n") {
                    $end->check();
                    usleep(1000);
                }
            };
            try {
                $job->pane->sendKeys(Key::CtrlD, $end);
                self::fail('The exit was reported as a successful EOF delivery.');
            } catch (PaneDied) {
                self::assertSame(23, $job->wait($end)->exitCode);
                self::assertStringContainsString('DONE', $job->pane->capture());
            }
            $this->expectException(PaneDied::class);
            $job->pane->sendText('late input', $end);
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacementBeforeNativeDispatchCannotReceiveInputOrBeRemoved(bool $bare): void
    {
        $race = new class {
            public ?\Closure $atSend = null;
        };
        $runner = self::intercept(static function (string $name, bool $after) use ($race): void {
            if (!$after && $name === 'send-keys' && $race->atSend !== null) {
                ($race->atSend)();
                $race->atSend = null;
            }
        });
        $dir = TmuxFixture::privateDirectory();
        $ran = $dir . '/runs';
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $args = [PHP_BINARY, '-r', 'file_put_contents($argv[1], "run\n", FILE_APPEND); echo "live\n"; fgets(STDIN); ', '--', $ran];
            $job = $server->startProgram(Program::argv(...$args));
            $end = Deadline::afterSeconds(4);
            $job->pane->waitForText('live', $end);
            $target = (string) $job->pane->id;
            $original = TmuxFixture::command($socket, 'display-message', '-p', '-t', $target, '#{pane_tty}');
            $race->atSend = static function () use ($socket, $target, $args, $bare): void {
                $replacement = $bare ? [] : ['--', ...$args];
                TmuxFixture::command($socket, 'respawn-pane', '-k', '-t', $target, ...$replacement);
            };
            try {
                $job->pane->sendText('foreign-user-input');
                self::fail('The replacement received the send.');
            } catch (StaleReference) {
            }
            self::assertNotSame($original, TmuxFixture::command($socket, 'display-message', '-p', '-t', $target, '#{pane_tty}'));
            try {
                $job->wait($end);
                self::fail('The replacement supplied a program result.');
            } catch (StaleReference) {
            }
            try {
                $job->close();
                self::fail('The replacement session was removed.');
            } catch (StaleReference) {
            }
            self::assertStringNotContainsString('foreign-user-input', TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $target));
            if ($bare) {
                self::assertSame("run\n", file_get_contents($ran));
            } else {
                do {
                    $end->check();
                    usleep(1000);
                } while (file_get_contents($ran) !== "run\nrun\n");
            }
        } finally {
            $server->close();
            if (is_file($ran)) {
                unlink($ran);
            }
            rmdir($dir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnEmptiedPaneIsNotTheProgramsResultAndIsKept(bool $ended): void
    {
        $release = TmuxFixture::release();
        if (!TmuxVersion::atLeast($release, '3.8')) {
            self::markTestSkipped("tmux $release cannot empty a pane.");
        }
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', $ended ? 'echo mine; exit 7' : 'echo mine; exec /bin/sleep 600'), $end);
            $target = $job->pane->id->value;
            // tmux 3.8 marks the emptied pane of a running program dead. Later releases clear its terminal name.
            $untilChanged = static function () use ($socket, $target, $end): void {
                while (str_starts_with(TmuxFixture::command($socket, 'display-message', '-p', '-t', $target, '#{pane_dead}#{pane_tty}'), '0/dev/')) {
                    $end->check();
                    usleep(5000);
                }
            };
            $ended ? $untilChanged() : $job->pane->waitForText('mine', $end);
            TmuxFixture::command($socket, 'respawn-pane', '-k', '-E', '-t', $target);
            if (!$ended) {
                // On tmux 3.8 the emptied pane then reads like the program's dead one.
                $untilChanged();
            }
            (new Process([TmuxFixture::executable(), '-N', '-S', $socket, 'display-message', '-I', '-t', $target], env: TmuxFixture::environment(), input: "theirs\n"))->mustRun();
            foreach ([static fn() => $job->pane->sendText('input'), static fn() => $job->wait(Deadline::afterSeconds(2)), $job->close(...)] as $call) {
                try {
                    $call();
                    self::fail('An emptied pane passed for the pane of the program.');
                } catch (StaleReference) {
                }
            }
            self::assertStringContainsString('theirs', TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $target));
        } finally {
            $server->close();
        }
    }

    #[TestWith(['exit 0'])]
    #[TestWith(['echo hooked; exit 3'])]
    public function testAHookForFailedCommandsDoesNotMakeAPaneLookEmptied(string $hook): void
    {
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            TmuxFixture::command($socket, 'new-session', '-d', '-s', 'keep', '/bin/sleep 600');
            TmuxFixture::command($socket, 'set-hook', '-g', 'command-error', "run-shell '$hook'");
            $end = Deadline::afterSeconds(10);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo out; exit 7'), $end);
            $result = $job->wait($end);
            self::assertSame(7, $result->exitCode);
            self::assertStringStartsWith("out\n", $result->visibleScreen);
            $job->close();
            self::assertSame("keep\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
        } finally {
            $server->close();
        }
    }

    public function testTheUsersConfigurationDoesNotReachAPrivateServer(): void
    {
        $home = TmuxFixture::privateDirectory();
        file_put_contents($home . '/.tmux.conf', "set-hook -g after-new-session 'split-window \"sleep 60\"'\n");
        $variables = [getenv('HOME'), $_ENV['HOME'] ?? null];
        putenv('HOME=' . $home);
        $_ENV['HOME'] = $home;
        $server = null;
        try {
            $server = Server::createPrivate(TmuxFixture::executable());
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'exit 7'));
            self::assertSame(7, $job->wait(Deadline::afterSeconds(5))->exitCode);
            $job->close();
        } finally {
            putenv($variables[0] === false ? 'HOME' : 'HOME=' . $variables[0]);
            $_ENV['HOME'] = $variables[1];
            if ($variables[1] === null) {
                unset($_ENV['HOME']);
            }
            $server?->close();
            unlink($home . '/.tmux.conf');
            rmdir($home);
        }
    }

    #[TestWith(['new-session', false])]
    #[TestWith(['new-session', true])]
    #[TestWith(['set-option', true])]
    #[TestWith(['respawn-pane', true])]
    #[TestWith(['released', true])]
    #[TestWith(['new-session', true, true])]
    public function testRecoveryNeverLaunchesTheSubjectAgain(string $lost, bool $afterDispatch, bool $closeBeforeRecovery = false): void
    {
        $dir = TmuxFixture::privateDirectory();
        $record = $dir . '/ran';
        $armed = true;
        $ownedDir = '';
        $runner = self::intercept(static function (string $name, bool $after, array $argv) use (&$ownedDir, $lost, $afterDispatch, &$armed): void {
            if (!$armed || $after !== $afterDispatch) {
                return;
            }
            if ($lost === 'released') {
                if ($name !== 'display-message' || glob($ownedDir . '/job-*/go') === []) {
                    return;
                }
            } elseif ($name !== $lost) {
                return;
            }
            $armed = false;
            throw new TransportFailure('Injected loss of the client response.', DispatchState::Started);
        });
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $ownedDir = dirname($socket);
            try {
                $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', 'file_put_contents($argv[1], "once\n", FILE_APPEND); exit(23);', '--', $record));
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                self::assertSame(32, strlen($failure->operationToken));
                if ($closeBeforeRecovery) {
                    $end = Deadline::afterSeconds(3);
                    $claim = $ownedDir . '/job-' . $failure->operationToken . '/staged/pid';
                    while (preg_match('/\A[1-9][0-9]*\n\z/', @file_get_contents($claim) ?: '') !== 1) {
                        $end->check();
                        usleep(1000);
                    }
                    $s->close();
                    self::assertNull($failure->recover($end));
                    self::assertFileDoesNotExist($record);
                    return;
                }
                $job = $failure->recover(Deadline::afterSeconds(3));
                if ($lost === 'released') {
                    self::assertNotNull($job);
                    self::assertSame(DispatchState::Started, $failure->program);
                    self::assertSame(23, $job->wait(Deadline::afterSeconds(3))->exitCode);
                    $job->close();
                    self::assertSame("once\n", file_get_contents($record));
                } else {
                    self::assertNull($job);
                    self::assertSame(DispatchState::NotStarted, $failure->program);
                    self::assertFileDoesNotExist($record);
                }
            }
            self::assertSame(0, $s->snapshot()->sessions()->count());
        } finally {
            $s->close();
            if (is_file($record)) {
                unlink($record);
            }
            rmdir($dir);
        }
    }

    #[TestWith(['not claimed'])]
    #[TestWith(['ended'])]
    public function testRecoveryRemovesALauncherInAnyState(string $launcher): void
    {
        $lose = true;
        $s = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use (&$lose): void {
            if ($name === 'respawn-pane' && $after && $lose) {
                $lose = false;
                throw new TransportFailure('Injected loss of the client response.', DispatchState::Started);
            }
        }));
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            try {
                $s->startProgram(Program::argv('/bin/true'), $end);
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                $claim = dirname($socket) . '/job-' . $failure->operationToken . '/claimed/pid';
            }
            while (preg_match('/\A[1-9][0-9]*\n\z/', $pid = @file_get_contents($claim) ?: '') !== 1) {
                $end->check();
                usleep(1000);
            }
            if ($launcher === 'ended') {
                // A launcher that waited too long exits, and tmux keeps its pane.
                (new Process(['/bin/kill', '-KILL', trim($pid)]))->mustRun();
                while (TmuxFixture::command($socket, 'display-message', '-p', '-t', 'libtmux-job-', '#{pane_dead}') !== "1\n") {
                    $end->check();
                    usleep(1000);
                }
            } else {
                unlink($claim);
            }
            self::assertNull($failure->recover($end));
            self::assertSame(0, $s->snapshot()->sessions()->count());
            self::assertSame([], glob(dirname($socket) . '/job-*'));
        } finally {
            $s->close();
        }
    }

    #[TestWith(['new-session', 'kill-server'])]
    #[TestWith(['respawn-pane', 'SIGKILL'])]
    #[TestWith(['respawn-pane', 'socket removed'])]
    #[TestWith(['released', 'kill-server'])]
    #[TestWith(['released', 'SIGKILL'])]
    #[TestWith(['released', 'socket removed'])]
    public function testRecoverySettlesOnceTheDaemonIsGone(string $lost, string $stop): void
    {
        $fault = new class {
            public ?string $directory = null;
        };
        $s = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use ($fault, $lost): void {
            if ($after && $fault->directory !== null && ($lost === 'released' ? glob($fault->directory . '/job-*/go') !== [] : $name === $lost)) {
                $fault->directory = null;
                throw new TransportFailure('Injected loss of the client response.', DispatchState::Started);
            }
        }));
        $program = '';
        $runs = static fn(string $program): bool => str_contains((string) @file_get_contents("/proc/$program/cmdline"), "sleep\x0060");
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(10);
            $daemon = trim(TmuxFixture::command($socket, 'start-server', ';', 'display-message', '-p', '#{pid}'));
            $fault->directory = dirname($socket);
            try {
                $s->startProgram(Program::argv('/bin/sh', '-c', "trap '' HUP; exec /bin/sleep 60"), $end);
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                $program = trim(TmuxFixture::command($socket, 'list-panes', '-a', '-F', '#{pane_pid}'));
            }
            while ($lost === 'released' && !$runs($program)) {
                $end->check();
                usleep(1000);
            }
            if ($stop === 'socket removed') {
                // A daemon keeps running without its socket file, so the missing file alone settles nothing.
                unlink($socket);
                self::assertRecoveryStopped($failure, StaleReference::class, static fn() => $failure->recover(Deadline::afterSeconds(5)));
                self::assertDirectoryExists("/proc/$daemon");
            }
            if ($stop === 'kill-server') {
                TmuxFixture::command($socket, 'kill-server');
            } else {
                (new Process(['/bin/kill', '-KILL', $daemon]))->mustRun();
            }
            while (preg_match('/\) [ZX] /', (string) @file_get_contents("/proc/$daemon/stat")) !== 1 && is_dir("/proc/$daemon")) {
                $end->check();
                usleep(1000);
            }
            $job = $failure->recover(Deadline::afterSeconds(5));
            if ($lost === 'released') {
                self::assertNotNull($job);
                self::assertTrue($runs($program));
                $job->close();
                self::assertFalse($runs($program), "Process $program outlived the close.");
            } else {
                self::assertNull($job);
            }
            self::assertSame([], glob(dirname($socket) . '/job-*'));
        } finally {
            try {
                $s->close();
            } finally {
                if ($program !== '' && $runs($program)) {
                    (new Process(['/bin/kill', '-KILL', $program]))->run();
                }
            }
        }
    }

    public function testASessionListingThatTmuxCutsShortDoesNotLoseAStagedJob(): void
    {
        $fault = new class {
            public bool $lose = true;
            public bool $cut = true;
        };
        $native = new SymfonyCommandRunner();
        $s = Server::createPrivate(TmuxFixture::executable(), runner: new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $fault): CommandResult {
            $reply = $native->run($argv, $end, $env, $stdin, $cancelled, $output);
            $branch = $argv[count($argv) - 2] ?? '';
            if ($fault->lose && str_starts_with($branch, CommandEncoding::branch(['new-session']) . ' ')) {
                $fault->lose = false;
                throw new TransportFailure('Injected loss of the client response.', DispatchState::Started);
            }
            if ($fault->cut && str_starts_with($branch, CommandEncoding::branch(['list-sessions']) . ' ')) {
                $fault->cut = false;
                // tmux prints a row up to the field that took too long, drops every row of a filter that did, and exits 0.
                $filtered = str_contains($branch, ' ' . CommandEncoding::branch(['-f']) . ' ');
                $stdout = $filtered ? '' : (string) preg_replace('/\|.*$/m', '|', $reply->stdout);
                return new CommandResult($reply->argv, $reply->exitCode, $stdout, $reply->stderr, $reply->durationSeconds, $reply->terminationSignal, $reply->dispatch);
            }
            return $reply;
        }));
        try {
            $end = Deadline::afterSeconds(10);
            try {
                $s->startProgram(Program::argv('/bin/true'), $end);
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                self::assertNull($failure->recover($end));
            }
            self::assertFalse($fault->cut);
            self::assertSame(0, $s->snapshot()->sessions()->count());
        } finally {
            $s->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConcurrentRecoverySharesPlaceholderCleanup(bool $interruptOwner): void
    {
        self::withStagedProgram(static function (Server $server, ProgramStartFailed $failure, string $pause, string $parked) use ($interruptOwner): void {
            $watchers = EventLoop::getIdentifiers();
            $end = Deadline::afterSeconds(3);
            if ($interruptOwner) {
                touch($pause);
            }
            $stopOwner = false;
            $cancelOwner = static function () use (&$stopOwner): bool {
                return $stopOwner;
            };
            $first = self::later(0, static fn() => $failure->recover($end, $cancelOwner));
            if ($interruptOwner) {
                while (!is_file($parked)) {
                    $end->check();
                    self::later(0.005, static fn() => null)();
                }
            }
            $second = self::later(0, static fn() => $failure->recover($end));
            try {
                if ($interruptOwner) {
                    $cancelAt = Deadline::afterSeconds(0.015);
                    self::assertRecoveryStopped($failure, Cancelled::class, static fn() => $failure->recover(
                        $end,
                        static fn(): bool => $cancelAt->remainingSeconds() === 0.0,
                    ));
                    self::assertRecoveryStopped($failure, TimedOut::class, static fn() => $failure->recover(Deadline::afterSeconds(0.015)));
                    $stopOwner = true;
                    self::assertRecoveryStopped($failure, Cancelled::class, $first);
                } else {
                    self::assertNull($first());
                }
            } finally {
                if (is_file($pause)) {
                    unlink($pause);
                }
                self::assertNull($second());
            }
            self::assertNull($failure->recover($end));
            self::assertSame($watchers, EventLoop::getIdentifiers());
            self::assertSame(0, $server->snapshot()->sessions()->count());
        });
    }

    public function testServerKeepsLaunchFilesUntilTheOwnedDaemonStops(): void
    {
        self::withStagedProgram(static function (Server $server, ProgramStartFailed $failure): void {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $pid);
            $directory = dirname($socket) . '/job-' . $failure->operationToken;
            (new \Symfony\Component\Process\Process(['/bin/kill', '-STOP', $pid]))->mustRun();
            $close = self::later(0, $server->close(...));
            try {
                // Detect shutdown's pending TERM while the stopped daemon still owns the launch.
                $end = Deadline::afterSeconds(1);
                do {
                    $end->check();
                    self::later(0.002, static fn() => null)();
                    $status = @file_get_contents("/proc/$pid/status") ?: '';
                    $termPending = preg_match('/^ShdPnd:\s+([0-9a-f]+)$/mi', $status, $pending) === 1
                        && ((int) hexdec(substr($pending[1], -4)) & (1 << 14)) !== 0;
                } while (!$termPending);
                self::assertDirectoryExists($directory);
            } finally {
                $close();
            }
            self::assertDirectoryDoesNotExist("/proc/$pid");
            self::assertDirectoryDoesNotExist(dirname($socket));
            self::assertNull($failure->recover(Deadline::afterSeconds(1)));
        });
    }

    /** @param callable(Server, ProgramStartFailed, string, string): void $test */
    private static function withStagedProgram(callable $test): void
    {
        $directory = TmuxFixture::privateDirectory();
        $created = $directory . '/created';
        $pause = $directory . '/pause';
        $parked = $directory . '/parked';
        $ran = $directory . '/ran';
        $wrapper = $directory . '/tmux';
        $tmux = escapeshellarg(TmuxFixture::executable());
        $marker = escapeshellarg($created);
        $newSession = escapeshellarg(CommandEncoding::branch(['new-session']));
        $listing = escapeshellarg(CommandEncoding::branch(['list-sessions']));
        $pauseFile = escapeshellarg($pause);
        $parkedFile = escapeshellarg($parked);
        file_put_contents($wrapper, <<<SH
            #!/bin/sh
            for arg; do
                case "\$arg" in
                    $newSession*) $tmux "\$@" || exit \$?; : > $marker; exec /bin/sleep 3 ;;
                    $listing*)
                        if [ -f $pauseFile ]; then
                            : > $parkedFile
                            while [ -f $pauseFile ]; do /bin/sleep 0.01; done
                        fi ;;
                esac
            done
            exec $tmux "\$@"
            SH);
        chmod($wrapper, 0o700);
        $server = Server::createPrivate($wrapper, runner: new RevoltRunner());
        try {
            try {
                $server->startProgram(
                    Program::argv('/usr/bin/touch', $ran),
                    cancelled: static fn(): bool => is_file($created),
                );
                self::fail('The cancelled start returned a job.');
            } catch (ProgramStartFailed $failure) {
                self::assertSame(DispatchState::NotStarted, $failure->program);
            }
            $test($server, $failure, $pause, $parked);
            self::assertFileDoesNotExist($ran);
        } finally {
            $server->close();
            foreach ([$wrapper, $created, $pause, $parked, $ran] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }

    /** @param class-string<\Throwable> $cause */
    private static function assertRecoveryStopped(ProgramStartFailed $original, string $cause, callable $recover): void
    {
        try {
            $recover();
            self::fail('The stopped recovery returned an outcome.');
        } catch (ProgramStartFailed $failure) {
            self::assertSame($original->operationToken, $failure->operationToken);
            self::assertSame($original->program, $failure->program);
            self::assertInstanceOf($cause, $failure->getPrevious());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDestructiveCleanupRequiresOriginalTopology(bool $linked): void
    {
        $s = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $other = $s->newSession('other', Program::argv('/bin/cat', '-u'));
            $job = $s->startProgram(Program::argv('/bin/cat', '-u'));
            $target = (string) $job->pane->id;
            if ($linked) {
                TmuxFixture::command($socket, 'link-window', '-s', $target, '-t', $other->id->value . ':9');
            } else {
                $job->pane->splitHorizontal(Program::argv('/bin/cat', '-u'));
            }
            $before = $s->snapshot()->panes()->count();
            try {
                $job->close();
                self::fail('Closing a job removed a later addition.');
            } catch (StaleReference) {
            }
            self::assertSame($before, $s->snapshot()->panes()->count());
        } finally {
            $s->close();
        }
    }

    #[TestWith(['new-window', true])]
    #[TestWith(['swap-pane', true])]
    #[TestWith(['new-window', false])]
    #[TestWith(['swap-pane', false])]
    #[TestWith(['respawn-pane', false])]
    public function testRemovingAJobKeepsWhatAnotherClientPutInItsSession(string $change, bool $started): void
    {
        $s = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use ($started): void {
            if ($name === 'respawn-pane' && !$after && !$started) {
                throw new \LibTmux\Exception\CancelledBeforeDispatch('The program was never launched.');
            }
        }));
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $other = $s->newSession('other', Program::argv('/bin/cat', '-u'));
            try {
                $job = $s->startProgram(Program::argv('/bin/cat', '-u'));
                self::assertTrue($started);
                $remove = $job->close(...);
            } catch (ProgramStartFailed $failure) {
                self::assertFalse($started);
                $remove = static fn() => $failure->recover(Deadline::afterSeconds(5));
            }
            $own = trim(TmuxFixture::command($socket, 'list-panes', '-s', '-t', 'libtmux-job-', '-F', '#{pane_id}'));
            TmuxFixture::command($socket, ...match ($change) {
                'new-window' => ['new-window', '-d', '-t', 'libtmux-job-', '--', '/bin/cat', '-u'],
                'respawn-pane' => ['respawn-pane', '-k', '-t', $own, '--', '/bin/cat', '-u'],
                default => ['swap-pane', '-d', '-s', $other->pane->id->value, '-t', $own],
            });
            $list = ['list-panes', '-a', '-F', '#{session_name}:#{window_id}:#{pane_id}:#{pane_pid}:#{pane_dead}'];
            $before = TmuxFixture::command($socket, ...$list);
            try {
                $remove();
                self::fail('The job was removed from a session that another client changed.');
            } catch (TransportFailure $failure) {
                self::assertInstanceOf($started ? StaleReference::class : ProgramStartFailed::class, $failure);
            }
            self::assertSame($before, TmuxFixture::command($socket, ...$list));
        } finally {
            $s->close();
        }
    }

    public function testRecoveryKeepsAnEmptiedPane(): void
    {
        $release = TmuxFixture::release();
        if (!TmuxVersion::atLeast($release, '3.8')) {
            self::markTestSkipped("tmux $release cannot empty a pane.");
        }
        $s = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after): void {
            if ($name === 'respawn-pane' && !$after) {
                throw new \LibTmux\Exception\CancelledBeforeDispatch('The program was never launched.');
            }
        }));
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            try {
                $s->startProgram(Program::argv('/bin/cat', '-u'));
                self::fail('The interrupted start returned a job.');
            } catch (ProgramStartFailed $failure) {
                $pane = trim(TmuxFixture::command($socket, 'list-panes', '-a', '-F', '#{pane_id}'));
            }
            TmuxFixture::command($socket, 'respawn-pane', '-k', '-E', '-t', $pane);
            (new Process([TmuxFixture::executable(), '-N', '-S', $socket, 'display-message', '-I', '-t', $pane], env: TmuxFixture::environment(), input: "theirs\n"))->mustRun();
            self::assertRecoveryStopped($failure, StaleReference::class, static fn() => $failure->recover(Deadline::afterSeconds(5)));
            self::assertStringContainsString('theirs', TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $pane));
        } finally {
            $s->close();
        }
    }

    #[TestWith(['split-window', true])]
    #[TestWith(['new-window', true])]
    #[TestWith(['split-window', false])]
    #[TestWith(['new-window', false])]
    public function testAPaneThatArrivesDuringTheRemovalIsKept(string $arrival, bool $started): void
    {
        $race = new class {
            public ?\Closure $arrive = null;
        };
        $s = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $name, bool $after) use ($race, $started): void {
            if ($name === 'respawn-pane' && !$after && !$started) {
                throw new \LibTmux\Exception\CancelledBeforeDispatch('The program was never launched.');
            }
            if ($name === 'kill-session' && !$after && $race->arrive !== null) {
                ($race->arrive)();
                $race->arrive = null;
            }
        }));
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $race->arrive = static fn(): string => TmuxFixture::command($socket, $arrival, '-d', '-t', 'libtmux-job-', '--', '/bin/cat', '-u');
            try {
                $s->startProgram(Program::argv('/bin/cat', '-u'))->close();
                self::fail('The session of another client was removed.');
            } catch (StaleReference) {
                self::assertTrue($started);
            } catch (ProgramStartFailed $failure) {
                self::assertFalse($started);
                self::assertRecoveryStopped($failure, StaleReference::class, static fn() => $failure->recover(Deadline::afterSeconds(5)));
            }
            self::assertNull($race->arrive);
            self::assertSame(2, $s->snapshot()->panes()->count());
        } finally {
            $s->close();
        }
    }

    public function testCancellationAfterRegistrationWithdrawsCreationPermission(): void
    {
        $runner = self::intercept(static function (string $name, bool $after): void {
            if ($name === 'new-session' && !$after) {
                throw new \LibTmux\Exception\CancelledBeforeDispatch('The staged command was never sent.');
            }
        });
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            try {
                $s->startProgram(Program::argv('/bin/true'));
                self::fail('A cancelled launch returned a job.');
            } catch (\LibTmux\Exception\CancelledBeforeDispatch) {
                $socket = $s->socketPath;
                self::assertNotNull($socket);
                self::assertStringNotContainsString('@libtmux_job_', TmuxFixture::command($socket, 'show-options', '-s'));
                self::assertSame(0, $s->snapshot()->sessions()->count());
            }
        } finally {
            $s->close();
        }
    }

    public function testBorrowedProgramRefusesBeforeCreatingASession(): void
    {
        $owner = Server::createPrivate(TmuxFixture::executable());
        try {
            $borrowed = Server::connect($owner->socketPath, executable: TmuxFixture::executable());
            try {
                $borrowed->startProgram(Program::argv('/bin/true'));
                self::fail('A borrowed server accepted a retained program.');
            } catch (UnsupportedFeature) {
                self::assertSame(0, $owner->snapshot()->sessions()->count());
            } finally {
                $borrowed->close();
            }
        } finally {
            $owner->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAClippedSoftWrapCannotSupplyACompleteLine(bool $live): void
    {
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $script = 'fgets(STDIN); echo "AAAAAAAA42\n", str_repeat("r\n", 203);';
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', $script));
            $pane = $job->pane->id->value;
            TmuxFixture::command($socket, 'resize-window', '-x', '8', '-y', '5', '-t', $pane);
            $job->pane->sendKeys(Key::Enter);
            $result = $job->wait(Deadline::afterSeconds(3));
            $native = TmuxFixture::command($socket, 'capture-pane', '-p', '-J', '-S', '-200', '-t', $pane);
            self::assertStringStartsWith("42\n", $native);
            self::assertTrue($result->clipped);
            self::assertFalse($result->firstLineComplete);
            self::assertNotContains('42', $result->completeLines());
            self::assertContains('r', $result->completeLines());
            $job->close();
        } finally {
            $s->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAHistoryClearCannotCertifyTheOldestVisibleLine(bool $live): void
    {
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $script = 'while (!file_exists($argv[1])) { usleep(1000); } echo $argv[2], "\n", str_repeat("r\n", 3), $argv[3];';
            TmuxFixture::command($socket, 'set-option', '-g', 'default-size', '8x5');
            foreach ([2000, 0] as $limit) {
                TmuxFixture::command($socket, 'set-option', '-g', 'history-limit', (string) $limit);
                foreach (['AAAAAAAA42', "AAAAAAAA\n42"] as $start) {
                    foreach (['', "\x1b[3J"] as $clear) {
                        $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go, $start, $clear));
                        $pane = (string) $job->pane->id;
                        self::assertSame("0|0\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{cursor_x}|#{cursor_y}'));
                        self::assertSame(str_repeat("\n", 5), TmuxFixture::command($socket, 'capture-pane', '-p', '-e', '-J', '-t', $pane));
                        touch($go);
                        $result = $job->wait(Deadline::afterSeconds(3));
                        $clipped = $limit === 0 || $clear !== '';
                        self::assertSame($clipped, $result->clipped);
                        self::assertSame(!$clipped, $result->firstLineComplete);
                        self::assertSame(!$clipped && str_contains($start, "\n"), in_array('42', $result->completeLines(), true));
                        self::assertContains('r', $result->completeLines());
                        self::assertSame(TmuxFixture::command($socket, 'capture-pane', '-p', '-J', '-t', $pane), $result->visibleScreen);
                        self::assertNotContains(' ', $result->history);
                        $job->close();
                        unlink($go);
                    }
                }
            }
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    #[TestWith(['screen'])]
    #[TestWith(['hook'])]
    #[TestWith(['pane-hook'])]
    #[TestWith(['window-hook'])]
    #[TestWith(['disabled'])]
    public function testStagingPreservesOwnerOutputAndOptions(string $mode): void
    {
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $state = new class {
            public ?string $socket = null;
            public bool $painted = false;
        };
        $runner = self::intercept(static function (string $name, bool $after) use ($state, $mode): void {
            $socket = $state->socket;
            if (!in_array($mode, ['screen', 'pane-hook'], true) || $name !== 'display-message' || $after || $socket === null || $state->painted || glob(dirname($socket) . '/job-*/claimed/pid') === []) {
                return;
            }
            $state->painted = true;
            if ($mode === 'pane-hook') {
                TmuxFixture::command($socket, 'set-hook', '-p', 'pane-died', 'set-option -g @owner-died yes');
                return;
            }
            $tty = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pane_tty}'));
            (new \Symfony\Component\Process\Process([PHP_BINARY, '-r', 'file_put_contents($argv[1], "OWNER\e[H");', '--', $tty]))->mustRun();
            $end = Deadline::afterSeconds(1);
            while (!str_contains(TmuxFixture::command($socket, 'capture-pane', '-p'), 'OWNER')) {
                $end->check();
            }
        });
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $state->socket = $socket;
            if ($mode === 'hook') {
                TmuxFixture::command($socket, 'set-hook', '-g', 'after-new-session', 'set-option -g @owner-ran yes');
            } elseif ($mode === 'window-hook') {
                TmuxFixture::command($socket, 'set-hook', '-gw', 'pane-died', 'set-option -g @owner-died yes');
            } elseif ($mode === 'disabled') {
                TmuxFixture::command($socket, 'set-option', '-g', 'scroll-on-clear', 'off');
            }
            $script = 'while (!file_exists($argv[1])) { usleep(1000); } echo "\nRESULT\n";';
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go));
            $pane = (string) $job->pane->id;
            self::assertSame("0\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{history_size}'));
            if ($mode === 'screen') {
                self::assertTrue($state->painted);
                self::assertStringStartsWith("OWNER\n", $job->pane->capture());
            } elseif ($mode === 'hook') {
                self::assertSame("yes\n", TmuxFixture::command($socket, 'show-options', '-gv', '@owner-ran'));
            } elseif ($mode === 'disabled') {
                self::assertSame("off\n", TmuxFixture::command($socket, 'show-options', '-gv', 'scroll-on-clear'));
            }
            touch($go);
            $result = $job->wait(Deadline::afterSeconds(3));
            self::assertContains('RESULT', $result->completeLines());
            if ($mode === 'pane-hook' || $mode === 'window-hook') {
                self::assertSame("yes\n", TmuxFixture::command($socket, 'show-options', '-gv', '@owner-died'));
            }
            if (trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{history_generation}')) === '') {
                self::assertTrue($result->clipped);
                self::assertFalse($result->firstLineComplete);
            }
            $job->close();
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    public function testTheHistoryMarkDoesNotConsumeOneOfTheTwoHundredProgramRows(): void
    {
        $dir = TmuxFixture::privateDirectory();
        $go = $dir . '/go';
        $server = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $script = 'while (!file_exists($argv[1])) { usleep(1000); } echo "first\n", str_repeat("r\n", 213);';
            TmuxFixture::command($socket, 'set-option', '-g', 'default-size', '1x5');
            $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go));
            $pane = (string) $job->pane->id;
            TmuxFixture::command($socket, 'resize-window', '-x', '1', '-y', '15', '-t', $pane);
            self::assertSame("0|0\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{cursor_x}|#{cursor_y}'));
            self::assertSame(str_repeat("\n", 15), TmuxFixture::command($socket, 'capture-pane', '-p', '-e', '-J', '-t', $pane));
            TmuxFixture::command($socket, 'resize-window', '-x', '8', '-y', '15', '-t', $pane);
            touch($go);
            $result = $job->wait(Deadline::afterSeconds(3));
            self::assertCount(200, $result->history);
            self::assertSame('first', $result->history[0]);
            if (trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{history_generation}')) === '') {
                self::assertFalse($result->clipped);
                self::assertContains('first', $result->completeLines());
            }
            $job->close();
        } finally {
            $server->close();
            if (is_file($go)) {
                unlink($go);
            }
            rmdir($dir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNativeHistoryEvictionCannotTurnAWrappedSuffixIntoALine(bool $live): void
    {
        $dir = TmuxFixture::privateDirectory();
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            TmuxFixture::command($socket, 'set-option', '-g', 'history-limit', '6');
            TmuxFixture::command($socket, 'set-option', '-g', 'default-size', '8x5');
            $script = 'while (!file_exists($argv[1])) { usleep(1000); } echo $argv[2], "\n", str_repeat("r\n", (int) $argv[3]);';
            foreach ([['AAAAAAAA42', 9], ["AAAAAAAA\n42", 9], ["AAAAAAAA\n42", 8]] as [$first, $rows]) {
                $go = $dir . '/go';
                $job = $server->startProgram(Program::argv(PHP_BINARY, '-r', $script, '--', $go, $first, (string) $rows));
                $pane = (string) $job->pane->id;
                touch($go);
                $result = $job->wait(Deadline::afterSeconds(3));
                self::assertSame("6|6\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{history_size}|#{history_limit}'));
                $native = TmuxFixture::command($socket, 'capture-pane', '-p', '-J', '-S', '-', '-t', $pane);
                $firstRows = $rows === 9 ? "42\n" : "AAAAAAAA\n42\n";
                self::assertSame($firstRows . str_repeat("r\n", $rows) . "\n", $native);
                $counter = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{history_collected}'));
                $clipped = $rows === 9 || $counter === '';
                self::assertSame(!$clipped, $result->firstLineComplete);
                self::assertSame($clipped, $result->clipped);
                self::assertSame($rows === 8, in_array('42', $result->completeLines(), true));
                self::assertContains('r', $result->completeLines());
                $job->close();
                unlink($go);
            }
        } finally {
            $server->close();
            if (is_file($dir . '/go')) {
                unlink($dir . '/go');
            }
            rmdir($dir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWrappedMarkerCrossingIntoTheVisibleScreenKeepsItsBeginning(bool $live): void
    {
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $live ? new RevoltRunner() : new SymfonyCommandRunner());
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $script = 'fgets(STDIN); echo "marker\n", str_repeat("x", 120), "\n";';
            TmuxFixture::command($socket, 'set-option', '-g', 'default-size', '8x5');
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', $script));
            $job->pane->sendKeys(Key::Enter);
            $result = $job->wait(Deadline::afterSeconds(3));
            self::assertContains('marker', $result->history);
            self::assertStringNotContainsString('marker', $result->visibleScreen);
            self::assertContains(str_repeat('x', 120), $result->completeLines());
            self::assertContains('marker', $result->completeLines());
            self::assertFalse($result->clipped);
            $job->close();
        } finally {
            $s->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testHolderLossPreservesTheDispatchBoundary(bool $afterDispatch): void
    {
        $race = new class {
            public ?\Closure $stop = null;
        };
        $runner = self::intercept(static function (string $name, bool $after) use ($race, $afterDispatch): void {
            if ($name === 'send-keys' && $afterDispatch === $after && $race->stop !== null) {
                ($race->stop)();
                $race->stop = null;
            }
        });
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $job = $s->startProgram(Program::argv('/bin/cat', '-u'));
            $pane = $job->pane->id->value;
            $tty = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_tty}'));
            $holder = self::holderFor($tty);
            $race->stop = static function () use ($holder): void {
                (new \Symfony\Component\Process\Process(['/bin/kill', '-KILL', $holder]))->mustRun();
                $end = Deadline::afterSeconds(1);
                do {
                    $end->check();
                    $stat = @file_get_contents("/proc/$holder/stat");
                    if ($stat === false || preg_match('/\) [ZX] /', $stat) === 1) {
                        break;
                    }
                    usleep(1000);
                } while (true);
            };
            try {
                $job->pane->sendText('marker');
                self::fail('An unpinned effect was reported successful.');
            } catch (TransportFailure $failure) {
                self::assertSame($afterDispatch ? DispatchState::Started : DispatchState::NotStarted, $failure->dispatch);
            }
            $screen = TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $pane);
            self::assertSame($afterDispatch, str_contains($screen, 'marker'));
            try {
                $job->close();
                self::fail('A lost holder authorized job cleanup.');
            } catch (TransportFailure) {
                self::assertSame($tty, trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_tty}')));
            }
        } finally {
            $s->close();
        }
    }

    public function testConcurrentWaitersShareTheResultAndCancelIndependently(): void
    {
        $s = Server::createPrivate(TmuxFixture::executable(), runner: new RevoltRunner());
        try {
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', 'fgets(STDIN); echo "done\n"; exit(23);'));
            $end = Deadline::afterSeconds(5);
            $cancelled = false;
            $join = self::later(0, static fn() => $job->wait($end));
            EventLoop::delay(0.02, static function () use (&$cancelled): void {
                $cancelled = true;
            });
            try {
                $job->wait($end, static function () use (&$cancelled): bool {
                    return $cancelled;
                });
                self::fail('A cancelled waiter was left waiting.');
            } catch (Cancelled) {
            }
            $job->pane->sendKeys(Key::Enter, $end);
            $result = $job->wait($end);
            self::assertSame($result, $join());
            self::assertSame(23, $result->exitCode);
            self::assertContains('done', $result->completeLines());
            $job->close();
        } finally {
            $s->close();
        }
    }

    public function testBusyCloseKeepsTheTerminalPinnedUntilTheOutstandingSendSettles(): void
    {
        $arrived = EventLoop::getSuspension();
        $gate = new class {
            /** @var \Revolt\EventLoop\Suspension<null>|null */
            public ?\Revolt\EventLoop\Suspension $resume = null;
        };
        $pause = static function (string $branch) use ($arrived, $gate): void {
            if (str_starts_with($branch, CommandEncoding::branch(['send-keys']) . ' ')) {
                $gate->resume = EventLoop::getSuspension();
                $arrived->resume();
                $gate->resume->suspend();
            }
        };
        $runner = new class (new RevoltRunner(), $pause) implements \LibTmux\Transport\ScopedCommandRunner {
            public readonly \LibTmux\Transport\ProcessScope $processes;
            /** @param \Closure(string): void $pause */
            public function __construct(private RevoltRunner $native, private \Closure $pause)
            {
                $this->processes = $native->processes;
            }
            public function forHandle(): self
            {
                return new self($this->native->forHandle(), $this->pause);
            }
            public function requireExecutable(string $executable): void
            {
                $this->native->requireExecutable($executable);
            }
            public function run(array $argv, Deadline $end, array $environment = [], string $stdin = '', ?callable $cancelled = null, OutputPolicy $output = new OutputPolicy()): CommandResult
            {
                ($this->pause)($argv[count($argv) - 2] ?? '');
                return $this->native->run($argv, $end, $environment, $stdin, $cancelled, $output);
            }
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $job = $server->startProgram(Program::argv('/bin/cat', '-u'));
            $pane = $job->pane->id->value;
            $tty = trim(TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_tty}'));
            $holder = self::holderFor($tty);
            $send = self::later(0, static fn() => $job->pane->sendText('after-close', Deadline::afterSeconds(6)));
            $arrived->suspend();
            try {
                $job->close();
                self::fail('A parked dispatch outlived its pin.');
            } catch (\LibTmux\Exception\TimedOut) {
                self::assertFileExists("/proc/$holder/status");
            } finally {
                $gate->resume?->resume();
            }
            try {
                $send();
                self::fail('A parked sender issued input after close.');
            } catch (ProgramClosed|Cancelled) {
            }
            self::assertStringNotContainsString('after-close', TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $pane));
            $job->close();
            self::assertSame(0, $server->snapshot()->sessions()->count());
            self::assertDirectoryDoesNotExist("/proc/$holder");
        } finally {
            $server->close();
        }
    }

    private static function holderFor(string $tty): string
    {
        $pid = getmypid();
        self::assertIsInt($pid);
        $children = file_get_contents("/proc/$pid/task/$pid/children");
        self::assertIsString($children);
        $holders = [];
        foreach (explode(' ', trim($children)) as $child) {
            $argv = @file_get_contents("/proc/$child/cmdline");
            if (is_string($argv) && str_ends_with($argv, "\0--\0" . $tty . "\0")) {
                $holders[] = $child;
            }
        }
        self::assertCount(1, $holders);
        return $holders[0];
    }

    public function testSessionLeaderKeepsItsControllingTerminalAndTheProgramKeepsItsArgv(): void
    {
        $dir = TmuxFixture::privateDirectory();
        $script = <<<'CHILD'
            require $argv[1];
            function procIdentity(): array {
                $data = file_get_contents('/proc/self/stat');
                $values = explode(' ', substr($data, strrpos($data, ') ') + 2));
                return [(int) getmypid(), (int) $values[3], (int) $values[4]];
            }
            $dir = $argv[2];
            putenv('PATH=' . $dir . PATH_SEPARATOR . getenv('PATH'));
            $before = procIdentity();
            $server = LibTmux\Server::createPrivate($argv[3]);
            try {
                foreach (['a=b', '-x'] as $name) {
                    $file = "$dir/subject";
                    $subject = 'file_put_contents($argv[1], serialize([file_get_contents("/proc/self/cmdline"), file_get_contents("/proc/self/stat"), stream_isatty(STDIN), stream_isatty(STDOUT), stream_isatty(STDERR)]));';
                    $args = [$name, '-n', '-r', $subject, '--', $file, '', "x\xff y", 'a=b'];
                    $job = $server->startProgram(LibTmux\Transport\Program::argv(...$args));
                    $result = $job->wait(LibTmux\Transport\Deadline::afterSeconds(3));
                    $job->close();
                    [$cmd, $stat, $in, $out, $err] = unserialize(file_get_contents($file), ['allowed_classes' => false]);
                    $fields = explode(' ', substr($stat, strrpos($stat, ') ') + 2));
                    if ($result->exitCode !== 0 || $cmd !== implode("\0", $args)."\0" || !($in && $out && $err) || $fields[2] !== $fields[5] || (int) $fields[4] <= 0) {
                        throw new RuntimeException('The program lost its argv, terminal or foreground process group.');
                    }
                }
                $after = procIdentity();
                if ($before[0] !== $before[1] || $before[2] !== 0 || $after !== $before) {
                    throw new RuntimeException('The session leader acquired a controlling terminal.');
                }
                echo "leader-kept-tty\n";
            } finally {
                $server->close();
            }
            CHILD;
        try {
            foreach (['a=b', '-x'] as $name) {
                symlink(PHP_BINARY, $dir . '/' . $name);
            }
            $leader = new \Symfony\Component\Process\Process(['/usr/bin/setsid', PHP_BINARY, '-r', $script, '--',
                dirname(__DIR__, 2) . '/vendor/autoload.php', $dir, TmuxFixture::executable()], timeout: 10);
            $leader->mustRun();
            self::assertSame("leader-kept-tty\n", $leader->getOutput());
        } finally {
            foreach (['subject', 'a=b', '-x'] as $file) {
                if (file_exists($dir . '/' . $file)) {
                    unlink($dir . '/' . $file);
                }
            }
            rmdir($dir);
        }
    }

    public function testAnOversizedRenderedLineStaysOutOfTheBoundedResult(): void
    {
        $s = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            // tmux can drop output still unread at the exit, so the program stays until its last line is on the screen.
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', 'fgets(STDIN); echo str_repeat("x", 1_100_000), "\nkept\n"; fgets(STDIN);'));
            $pane = $job->pane->id->value;
            TmuxFixture::command($socket, 'resize-window', '-x', '6000', '-y', '5', '-t', $pane);
            $job->pane->sendKeys(Key::Enter);
            $job->pane->waitForText('kept', Deadline::afterSeconds(8));
            $job->pane->sendKeys(Key::Enter);
            $result = $job->wait(Deadline::afterSeconds(8));
            self::assertContains('kept', $result->completeLines());
            self::assertTrue($result->clipped);
            self::assertStringNotContainsString('xxxx', implode("\n", $result->completeLines()));
            self::assertLessThanOrEqual(1_048_576, strlen(implode("\n", $result->history)) + strlen($result->visibleScreen));
            $job->close();
        } finally {
            $s->close();
        }
    }

    public function testAReplacementDuringCaptureCannotSupplyTheOriginalResult(): void
    {
        $race = new class {
            public ?\Closure $replace = null;
        };
        $runner = self::intercept(static function (string $command, bool $after) use ($race): void {
            if ($command === 'capture-pane' && $after && $race->replace !== null) {
                ($race->replace)();
                $race->replace = null;
            }
        });
        $s = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', 'echo "old\n"; exit(23);'));
            $pane = $job->pane->id->value;
            $race->replace = static fn() => TmuxFixture::command($socket, 'respawn-pane', '-k', '-t', $pane, '--', '/bin/cat', '-u');
            try {
                $job->wait(Deadline::afterSeconds(4));
                self::fail('A pane that was replaced during the capture supplied a result.');
            } catch (StaleReference) {
            }
            self::assertNull($race->replace);
            self::assertSame("0\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $pane, '#{pane_dead}'));
            try {
                $job->close();
                self::fail('The replacement was removed.');
            } catch (StaleReference) {
            }
        } finally {
            $s->close();
        }
    }

    #[TestWith(['after-display-message'])]
    #[TestWith(['after-capture-pane'])]
    public function testAReplacementBetweenTheCommandsOfOneReadIsRefused(string $hook): void
    {
        $race = new class {
            public ?\Closure $arm = null;
        };
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::intercept(static function (string $command, bool $after) use ($race): void {
            if ($command === 'capture-pane' && !$after && $race->arm !== null) {
                ($race->arm)();
                $race->arm = null;
            }
        }));
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $job = $server->startProgram(Program::argv('/bin/sh', '-c', 'echo original; exit 7'));
            $pane = $job->pane->id->value;
            // tmux runs the hook after the first command of its kind, and the rest of the list after the hook.
            $race->arm = static function () use ($socket, $pane, $hook): void {
                TmuxFixture::command($socket, 'set-hook', '-g', $hook . '[0]', "respawn-pane -k -t $pane 'echo THEIRS; exec /bin/sleep 600'");
                TmuxFixture::command($socket, 'set-hook', '-g', $hook . '[1]', "run-shell 'sleep 0.5'");
            };
            try {
                $result = $job->wait(Deadline::afterSeconds(10));
                self::fail('A wait returned the rows of another program: ' . implode('|', $result->completeLines()));
            } catch (StaleReference) {
            }
            self::assertNull($race->arm);
            TmuxFixture::command($socket, 'set-hook', '-gu', $hook);
            self::assertStringContainsString('THEIRS', TmuxFixture::command($socket, 'capture-pane', '-p', '-t', $pane));
        } finally {
            $server->close();
        }
    }

    public function testAlternateScreenMatchesTheNativeViewOfTheCompletedPane(): void
    {
        $s = Server::createPrivate(TmuxFixture::executable());
        try {
            $socket = $s->socketPath;
            self::assertNotNull($socket);
            $job = $s->startProgram(Program::argv(PHP_BINARY, '-r', 'echo "main\r\n\e[?1049h\e[2J\e[Halternate\r\n"; fgets(STDIN);'));
            $end = Deadline::afterSeconds(4);
            $job->pane->waitForText('alternate', $end);
            self::assertSame("1\n", TmuxFixture::command($socket, 'display-message', '-p', '-t', $job->pane->id->value, '#{alternate_on}'));
            $job->pane->sendKeys(Key::Enter);
            $result = $job->wait($end);
            $screen = TmuxFixture::command($socket, 'capture-pane', '-p', '-J', '-t', $job->pane->id->value);
            self::assertSame(0, $result->exitCode);
            self::assertSame($screen, $result->visibleScreen);
            $job->close();
        } finally {
            $s->close();
        }
    }

    #[TestWith(['command-error', 2.3, 'built in'])]
    #[TestWith(['after-display-message', 0.6, 'built in'])]
    #[TestWith(['after-display-message', 0.6, 'passes commands on'])]
    #[TestWith(['after-display-message', 0.6, 'starts commands itself'])]
    public function testASlowHookOfAnotherClientDoesNotEndTheDaemonWithAClose(string $hook, float $seconds, string $kind): void
    {
        $release = TmuxFixture::release();
        if (TmuxVersion::atLeast($release, '3.8')) {
            self::markTestSkipped("tmux $release does not end with a client that waits for a hook.");
        }
        $native = new RevoltRunner();
        $server = Server::createPrivate(TmuxFixture::executable(), runner: match ($kind) {
            'built in' => $native,
            'passes commands on' => self::scoped(new CallbackRunner($native->run(...)), $native),
            default => self::scoped(self::ownRunner(), $native),
        });
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(20);
            TmuxFixture::command($socket, 'new-session', '-d', '-s', 'keep', '/bin/sleep 600');
            $job = $server->startProgram(Program::argv('/bin/sleep', '600'), $end);
            TmuxFixture::command($socket, 'set-hook', '-g', $hook, "run-shell 'sleep $seconds; echo saved'");
            $closed = self::later(0.3, $job->close(...));
            try {
                $job->wait($end);
                self::fail('Closing an unsettled job supplied a result.');
            } catch (ProgramClosed) {
            }
            $closed();
            usleep((int) ($seconds * 1_000_000) + 300_000);
            TmuxFixture::command($socket, 'set-hook', '-gu', $hook);
            self::assertSame("keep\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
        } finally {
            $server->close();
        }
    }

    public function testACustomRunnerKeepsTheDaemonAliveWhileAnotherFiberSuspendsInAsk(): void
    {
        $release = TmuxFixture::release();
        if (TmuxVersion::atLeast($release, '3.8')) {
            self::markTestSkipped("tmux $release does not end with a client that waits for a hook.");
        }
        $native = new RevoltRunner();
        $server = Server::createPrivate(TmuxFixture::executable(), runner: self::scoped(self::ownRunner(), $native));
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $end = Deadline::afterSeconds(20);
            TmuxFixture::command($socket, 'new-session', '-d', '-s', 'keep', '/bin/sleep 600');
            $job = $server->startProgram(Program::argv('/bin/sleep', '600'), $end);
            TmuxFixture::command($socket, 'set-hook', '-g', 'after-display-message', "run-shell 'sleep 0.6; echo saved'");
            // Hold another fiber suspended inside ask(NotStarted) while ownRunner() polls cancelled() directly.
            $other = self::later(0.05, static fn() => ProcessScope::ask(static function (): bool {
                $pause = EventLoop::getSuspension();
                EventLoop::delay(1.2, static fn() => $pause->resume());
                $pause->suspend();
                return false;
            }, DispatchState::NotStarted));
            $closed = self::later(0.3, $job->close(...));
            try {
                $job->wait($end);
                self::fail('Closing an unsettled job supplied a result.');
            } catch (ProgramClosed) {
            }
            $closed();
            $other();
            usleep(900_000);
            TmuxFixture::command($socket, 'set-hook', '-gu', 'after-display-message');
            self::assertSame("keep\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
        } finally {
            $server->close();
        }
    }

    /** Wrap a runner with Revolt's ProcessScope so concurrent close() suspends instead of blocking the loop thread. */
    private static function scoped(CallbackRunner $inner, RevoltRunner $native): ScopedCommandRunner
    {
        return new class ($inner, $native->processes) implements ScopedCommandRunner {
            public function __construct(
                private readonly CallbackRunner $inner,
                public readonly ProcessScope $processes,
            ) {}

            public function forHandle(): self
            {
                return $this;
            }

            public function requireExecutable(string $executable): void {}

            public function run(
                array $argv,
                Deadline $deadline,
                array $environment = [],
                string $stdin = '',
                ?callable $cancelled = null,
                OutputPolicy $output = new OutputPolicy(),
            ): CommandResult {
                return $this->inner->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
            }
        };
    }

    public function testACloseBesideALongHookEndsInTime(): void
    {
        $server = Server::createPrivate(TmuxFixture::executable(), runner: new RevoltRunner());
        try {
            $socket = $server->socketPath;
            self::assertNotNull($socket);
            $job = $server->startProgram(Program::argv('/bin/sleep', '600'), Deadline::afterSeconds(10));
            TmuxFixture::command($socket, 'set-hook', '-g', 'after-display-message', "run-shell 'sleep 5'");
            $wait = self::later(0, static fn(): ProgramResult => $job->wait(Deadline::afterSeconds(20)));
            $close = self::later(0.5, $job->close(...));
            $limit = Deadline::afterSeconds(4);
            try {
                $close();
                self::assertTrue(TmuxVersion::atLeast(TmuxFixture::release(), '3.8'), 'The close ended a command that waits for a hook.');
            } catch (TimedOut) {
                self::assertFalse(TmuxVersion::atLeast(TmuxFixture::release(), '3.8'), 'The close waited for the hook.');
            }
            self::assertGreaterThan(0.0, $limit->remainingSeconds());
            try {
                $wait();
                self::fail('Closing an unsettled job supplied a result.');
            } catch (ProgramClosed) {
            }
            $job->close();
            self::assertSame(0, $server->snapshot()->sessions()->count());
        } finally {
            $server->close();
        }
    }

    public function testClosingBeforeCompletionWakesAllWaiters(): void
    {
        $s = Server::createPrivate(TmuxFixture::executable(), runner: new RevoltRunner());
        try {
            $job = $s->startProgram(Program::argv('/bin/cat', '-u'));
            $closed = self::later(0.025, $job->close(...));
            try {
                $job->wait(Deadline::afterSeconds(2));
                self::fail('Closing an unsettled job supplied a fake result.');
            } catch (ProgramClosed) {
            }
            $closed();
            self::assertSame(0, $s->snapshot()->sessions()->count());
        } finally {
            $s->close();
        }
    }

    /** @param callable(): mixed $work
     * @return \Closure(): mixed
     */
    private static function later(float $delay, callable $work): \Closure
    {
        $task = new class {
            public mixed $value = null;
            public ?\Throwable $failure = null;
            public bool $done = false;
            /** @var \Revolt\EventLoop\Suspension<null>|null */
            public ?\Revolt\EventLoop\Suspension $waiter = null;
        };
        EventLoop::delay($delay, static function () use ($work, $task): void {
            try {
                $task->value = $work();
            } catch (\Throwable $failure) {
                $task->failure = $failure;
            } finally {
                $task->done = true;
                $task->waiter?->resume();
            }
        });
        return static function () use ($task): mixed {
            if (!$task->done) {
                $task->waiter = EventLoop::getSuspension();
                $task->waiter->suspend();
            }
            if ($task->failure !== null) {
                throw $task->failure;
            }
            return $task->value;
        };
    }

    /** A runner that asks the cancellation callback without the library's help, and so does not say how far a command got. */
    private static function ownRunner(): CallbackRunner
    {
        return new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled): CommandResult {
            $from = microtime(true);
            $process = new Process($argv, null, $env, $stdin);
            $process->start();
            while ($process->isRunning()) {
                if ($cancelled !== null && $cancelled()) {
                    $process->stop(0);
                    throw new Cancelled('The command was cancelled.', DispatchState::Started);
                }
                $pause = EventLoop::getSuspension();
                EventLoop::delay(0.005, static fn() => $pause->resume());
                $pause->suspend();
            }
            return new CommandResult($argv, $process->getExitCode() ?? 255, $process->getOutput(), $process->getErrorOutput(), microtime(true) - $from);
        });
    }

    /** @param callable(string, bool, non-empty-list<string>): void $hook */
    private static function intercept(callable $hook): CallbackRunner
    {
        $runner = new SymfonyCommandRunner();
        return new CallbackRunner(static function (array $argv, Deadline $end, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($hook, $runner): CommandResult {
            // The last command of a list names it.
            $commands = explode(' ; ', $argv[count($argv) - 2] ?? '');
            $encoded = $commands[count($commands) - 1];
            $name = '';
            foreach (['new-session', 'respawn-pane', 'set-option', 'display-message', 'send-keys', 'capture-pane', 'kill-session'] as $command) {
                if (str_starts_with($encoded, CommandEncoding::branch([$command]) . ' ')) {
                    $name = $command;
                    break;
                }
            }
            $hook($name, false, $argv);
            $result = $runner->run($argv, $end, $env, $stdin, $cancelled, $output);
            $hook($name, true, $argv);
            return $result;
        });
    }
}
