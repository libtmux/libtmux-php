<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use Fiber;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\OutputLost;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\OutputSubscription;
use LibTmux\Server;
use LibTmux\SessionTarget;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Tests\Support\ObserverWire;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;
use Symfony\Component\Process\Process;

final class OutputSubscriptionTest extends TestCase
{
    public function testWorkerRepliesWhileAnIndependentReadIsPending(): void
    {
        $binary = TmuxFixture::executable();
        $end = Deadline::afterSeconds(5);
        $server = Server::createPrivate($binary, $end, runner: new RevoltRunner());
        try {
            $worker = $server->newSession('calc', Program::argv(PHP_BINARY, '-r', '$n = (int) fgets(STDIN); echo "answer=", 7 * $n, "\n"; fgets(STDIN);'), $end);
            $session = $server->snapshot($end)->sessions()->one();
            if (!in_array($server->snapshot($end)->release, ['3.7', '3.7a', '3.8'], true)) {
                $this->expectException(\LibTmux\Exception\UnsupportedFeature::class);
                $server->watchOutput($session, $end);
                return;
            }
            $feed = $server->watchOutput($session, $end);
            try {
                $reader = new Fiber(static function () use ($feed, $worker, $end): bool {
                    $text = '';
                    while (($chunk = $feed->next($end)) !== null) {
                        self::assertEquals($worker->pane->id, $chunk->paneId);
                        $text .= $chunk->bytes;
                        if (str_contains($text, "answer=42\r\n")) {
                            return true;
                        }
                    }

                    return false;
                });
                $reader->start();
                self::assertTrue($reader->isSuspended());
                $worker->pane->sendText('6', $end);
                $worker->pane->sendKeys(Key::Enter, $end);
                self::until($reader->isTerminated(...), $end);
                self::assertSame(true, $reader->getReturn(), 'The feed closed before the worker replied.');
            } finally {
                $feed->close();
            }
            self::assertNull($feed->next($end));
        } finally {
            $server->close();
        }
    }

    public function testNullSessionsAndFiniteRunnersRefuseBeforeDaemonIo(): void
    {
        $directory = TmuxFixture::privateDirectory();
        $trace = $directory . '/calls';
        $launcher = $directory . '/tmux';
        file_put_contents($launcher, "#!/bin/sh\ntouch " . escapeshellarg($trace) . "\nexit 1\n");
        chmod($launcher, 0o700);
        $owner = Server::createPrivate(TmuxFixture::executable());
        try {
            $owner->newSession('sample');
            $session = $owner->snapshot()->sessions()->one();
            $custom = new CallbackRunner(static fn() => self::fail('A finite-only callback was invoked.'));
            foreach ([new RevoltRunner(), new SymfonyCommandRunner(), $custom] as $runner) {
                $server = Server::connect(socketPath: $directory . '/absent', executable: $launcher, runner: $runner);
                try {
                    foreach ($runner instanceof RevoltRunner ? [null] : [null, $session] as $argument) {
                        try {
                            $server->watchOutput($argument);
                            self::fail('An unavailable observer opened.');
                        } catch (UnsupportedFeature) {
                            self::assertFileDoesNotExist($trace);
                        }
                    }
                    try {
                        $server->watchOutput();
                        self::fail('A zero-argument subscription opened.');
                    } catch (UnsupportedFeature) {
                        self::assertFileDoesNotExist($trace);
                    }
                } finally {
                    $server->close();
                }
            }
        } finally {
            $owner->close();
            unlink($launcher);
            if (is_file($trace)) {
                unlink($trace);
            }
            rmdir($directory);
        }
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function hooks(): array
    {
        return [
            'switch on attach' => ['client-attached', 'switch-client -c CHILD -t other', 'redirect'],
            'switch after listing' => ['after-list-clients', 'switch-client -c CHILD -t other', 'redirect'],
            'remove ignore-size after listing' => ['after-list-clients', 'refresh-client -t CHILD -f !ignore-size', 'unverified-client'],
            'add no-output after listing' => ['after-list-clients', 'refresh-client -t CHILD -f no-output', 'unverified-client'],
            'restore flags' => ['after-list-clients', 'refresh-client -t CHILD -f no-output ; refresh-client -t CHILD -f ignore-size,!no-output', null],
            'bare greeting' => ['client-attached', 'display-message -p friendly-greeting', 'protocol'],
            'late plausible pane record' => ['client-attached', 'if-shell -b "sleep 0.30" { display-message -p "%output %0 owner-line" }', 'protocol'],
        ];
    }

    #[DataProvider('hooks')]
    public function testAttachReadinessAndPostAttachBlocksRespectOwnerHooks(string $event, string $action, ?string $expected): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $pane, string $socket, Deadline $end) use ($event, $action, $expected): void {
            $directory = TmuxFixture::privateDirectory();
            $launcher = $directory . '/tmux';
            $binary = escapeshellarg(TmuxFixture::executable());
            // Install the owner's hook once the direct observer PID is known. The wrapper then execs tmux.
            $hook = str_replace('CHILD', 'client-' . "'" . '"$$"' . "'", escapeshellarg($action));
            $code = "#!/bin/sh\nif [ \"\$5\" = -C ] && [ \"\$6\" = attach-session ]; then\n"
                . "  $binary -N -S \"\$4\" set-hook -g " . escapeshellarg($event) . " $hook || exit 92\nfi\nexec $binary \"\$@\"\n";
            file_put_contents($launcher, $code);
            chmod($launcher, 0o700);
            $reader = Server::connect(socketPath: $socket, executable: $launcher, runner: new RevoltRunner());
            $feed = null;
            try {
                $owner->newSession('other', Program::argv('/bin/cat', '-u'), $end);
                $session = $reader->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
                try {
                    $feed = $reader->watchOutput($session, $end);
                    if ($expected === null) {
                        self::assertInstanceOf(OutputSubscription::class, $feed);
                    } else {
                        $feed->next($end);
                        self::fail('Ambiguous or redirected data reached the application.');
                    }
                } catch (OutputLost $failure) {
                    if ($expected === 'redirect') {
                        self::assertContains($failure->reason, ['unverified-client', 'session-changed']);
                    } else {
                        self::assertSame($expected, $failure->reason);
                    }
                    if (str_starts_with($action, 'if-shell -b')) {
                        self::assertNotNull($feed, 'The hook must fire after watchOutput returned ready.');
                    }
                    if ($feed !== null) {
                        $feed->close();
                        try {
                            $feed->next($end);
                            self::fail('Close erased an observed loss.');
                        } catch (OutputLost $later) {
                            self::assertSame($failure, $later);
                        }
                    }
                }
                self::assertStringNotContainsString('owner-line', $pane->pane->capture(deadline: $end));
                self::assertStringContainsString(explode(' ', $action)[0], TmuxFixture::command($socket, 'show-hooks', '-g', $event));
            } finally {
                $feed?->close();
                TmuxFixture::command($socket, 'set-hook', '-gu', $event);
                $reader->close();
                unlink($launcher);
                rmdir($directory);
            }
            self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
        });
    }

    public function testANativeStatusMessageEndsTheOutputSubscription(): void
    {
        self::withLiveServer(static function (Server $server, SessionTarget $target, string $socket, Deadline $end): void {
            $feed = $server->watchOutput($server->snapshot($end)->sessions()->one(), $end);
            try {
                $client = trim(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_name}'));
                TmuxFixture::command($socket, 'display-message', '-c', $client, 'Maintenance at noon');
                $feed->next(Deadline::afterSeconds(0.8));
                self::fail('The observer accepted a status message with an uncertain boundary.');
            } catch (OutputLost $loss) {
                self::assertSame('protocol', $loss->reason);
            } finally {
                $feed->close();
            }
        });
    }

    public function testMutedNativeClientLosesTheMiddleLineUntilRedraw(): void
    {
        self::withLiveServer(static function (Server $server, SessionTarget $target, string $socket, Deadline $end): void {
            $feed = $server->watchOutput($server->snapshot($end)->sessions()->one(), $end);
            try {
                $client = trim(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_name}'));
                self::assertMatchesRegularExpression('/\Aclient-[1-9][0-9]*\z/', $client);
                $send = static function (string $line) use ($target, $end): void {
                    $target->pane->sendText($line, $end);
                    $target->pane->sendKeys(Key::Enter, $end);
                };
                $send('first-line');
                self::assertStringContainsString('first-line', self::through($feed, "first-line\r\n", $end));
                TmuxFixture::command($socket, 'refresh-client', '-t', $client, '-f', 'no-output');
                $send('middle-line');
                self::assertStringContainsString('middle-line', $target->pane->capture(deadline: $end));
                TmuxFixture::command($socket, 'refresh-client', '-t', $client, '-f', '!no-output');
                $send('last-line');
                $after = self::through($feed, "last-line\r\n", $end);
                self::assertStringNotContainsString('middle-line', $after);
                self::assertStringContainsString('middle-line', $target->pane->capture(deadline: $end));
            } finally {
                $feed->close();
            }
        });
    }

    public function testReadersKeepIndependentMembershipWaitsAndClose(): void
    {
        self::withLiveServer(static function (Server $server, SessionTarget $target, string $socket, Deadline $end): void {
            $one = $server->snapshot($end)->sessions()->one();
            $first = $server->watchOutput($one, $end);
            $new = $target->pane->splitHorizontal(Program::argv('/bin/cat', '-u'), deadline: $end);
            $two = $server->snapshot($end)->sessions()->one();
            $second = $server->watchOutput($two, $end);
            try {
                self::assertSame(1, substr_count(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'), "\n"));
                $new->sendText('only-second', $end);
                $new->sendKeys(Key::Enter, $end);
                $seen = '';
                while (!str_contains($seen, 'only-second')) {
                    $chunk = $second->next($end);
                    self::assertNotNull($chunk);
                    self::assertEquals($new->id, $chunk->paneId);
                    $seen .= $chunk->bytes;
                }
                try {
                    $first->next(Deadline::afterSeconds(0.05));
                    self::fail('The earlier snapshot included a later physical pane.');
                } catch (TimedOut) {
                }
                $cancel = false;
                EventLoop::delay(0.02, static function () use (&$cancel): void {
                    $cancel = true;
                });
                try {
                    $first->next($end, static function () use (&$cancel): bool {
                        return $cancel;
                    });
                    self::fail('An idle reader ignored cancellation.');
                } catch (Cancelled) {
                }
                $settled = false;
                EventLoop::defer(static function () use ($first, $end, &$settled): void {
                    try {
                        $first->next($end);
                        self::fail('A second read was admitted on the same feed.');
                    } catch (LogicException) {
                        $settled = true;
                    }
                    $first->close();
                });
                self::assertNull($first->next($end));
                self::assertTrue($settled);
                $target->pane->sendText('still-attached', $end);
                self::assertStringContainsString('still-attached', self::through($second, 'still-attached', $end));
            } finally {
                $second->close();
                $first->close();
            }
            self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
        });
    }

    public function testRegistrationSkipsOnlyRecordsAlreadyAtTheParser(): void
    {
        self::withLiveServer(static function (Server $server, SessionTarget $target, string $socket, Deadline $end): void {
            ObserverWire::withHandle($socket, static function (Server $readerHandle, ObserverWire $wire) use ($target, $socket, $end): void {
                $first = $second = $third = null;
                $readers = [];
                try {
                    $session = $readerHandle->snapshot($end)->sessions()->one();
                    $existing = EventLoop::getIdentifiers();
                    $first = $readerHandle->watchOutput($session, $end);
                    $readers = array_filter(
                        array_diff(EventLoop::getIdentifiers(), $existing),
                        static fn(string $id): bool => EventLoop::getType($id) === CallbackType::Readable,
                    );
                    self::assertCount(2, $readers);
                    foreach ($readers as $reader) {
                        EventLoop::disable($reader);
                    }
                    // An ordinary native client writes while the observer cannot drain its kernel pipe.
                    TmuxFixture::command($socket, 'send-keys', '-t', $target->pane->id->value, '-l', 'kernel-line');
                    self::assertStringContainsString('kernel-line', $target->pane->waitForText('kernel-line', $end));
                    $second = $readerHandle->watchOutput($session, $end);
                    foreach ($readers as $reader) {
                        EventLoop::enable($reader);
                    }
                    self::assertStringContainsString('kernel-line', self::through($first, 'kernel-line', $end));
                    self::assertStringContainsString('kernel-line', self::through($second, 'kernel-line', $end));

                    // Split a single wire record at a known byte in the real child's stdout.
                    $prefix = '%output ' . $target->pane->id->value . ' ';
                    $wire->write($prefix . "before-partial\n" . $prefix . 'partial-', $end);
                    self::assertSame('before-partial', self::through($first, 'before-partial', $end));
                    self::assertSame('before-partial', self::through($second, 'before-partial', $end));
                    $third = $readerHandle->watchOutput($session, $end);
                    $wire->write("record\n%output " . $target->pane->id->value . " fresh-record\n", $end);
                    foreach ([$first, $second] as $earlier) {
                        self::assertSame('partial-recordfresh-record', self::through($earlier, 'fresh-record', $end));
                    }
                    self::assertSame('fresh-record', self::through($third, 'fresh-record', $end));
                } finally {
                    foreach (array_intersect($readers, EventLoop::getIdentifiers()) as $reader) {
                        EventLoop::enable($reader);
                    }
                    $third?->close();
                    $second?->close();
                    $first?->close();
                }
            });
        });
    }

    public function testOnlyQualifiedClientDaemonPairsSpawnAControlProcess(): void
    {
        $selected = getenv('LIBTMUX_TEST_CONTROL_CLIENT');
        $binary = is_string($selected) && $selected !== '' ? $selected : TmuxFixture::executable();
        $client = trim(substr((new Process([$binary, '-V']))->mustRun()->getOutput(), 5));
        $end = Deadline::afterSeconds(5);
        $owner = Server::createPrivate(TmuxFixture::executable(), $end);
        $directory = TmuxFixture::privateDirectory();
        $launcher = $directory . '/tmux';
        $trace = $directory . '/control-attach';
        $reader = null;
        try {
            $target = $owner->newSession('matrix', Program::argv('/bin/cat', '-u'), $end);
            $daemon = $owner->snapshot($end)->release;
            file_put_contents($launcher, "#!/bin/sh\n" . 'if [ "$5" = -C ] && [ "$6" = attach-session ]; then echo "$$" >> '
                . escapeshellarg($trace) . "; fi\nexec " . escapeshellarg($binary) . ' "$@"' . "\n");
            chmod($launcher, 0o700);
            $reader = Server::connect(executable: $launcher, socketPath: $owner->socketPath, runner: new RevoltRunner());
            $session = $reader->snapshot($end)->sessions()->one();
            if ($client === $daemon && in_array($daemon, ['3.7', '3.7a', '3.8'], true)) {
                $feed = $reader->watchOutput($session, $end);
                try {
                    self::assertSame(file_get_contents($trace), TmuxFixture::command((string) $owner->socketPath, 'list-clients', '-F', '#{client_pid}'));
                } finally {
                    $feed->close();
                }
            } else {
                try {
                    $reader->watchOutput($session, $end);
                    self::fail("Unqualified client $client attached to daemon $daemon.");
                } catch (UnsupportedFeature $failure) {
                    self::assertStringContainsString("client $client and daemon $daemon", $failure->getMessage());
                    self::assertFileDoesNotExist($trace);
                }
            }
            $target->pane->sendText('ordinary-command', $end);
            self::assertStringContainsString('ordinary-command', $reader->pane($session->paneRows()->one()->pane->ref)->capture(deadline: $end));
        } finally {
            $reader?->close();
            $owner->close();
            if (is_file($trace)) {
                unlink($trace);
            }
            if (is_file($launcher)) {
                unlink($launcher);
            }
            rmdir($directory);
        }
    }

    public function testChildOfAForkingLauncherCannotProveItsIdentity(): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $target, string $socket, Deadline $end): void {
            $directory = TmuxFixture::privateDirectory();
            $launcher = $directory . '/tmux';
            $binary = escapeshellarg(TmuxFixture::executable());
            $script = <<<'SH'
                if [ "$5" = -C ] && [ "$6" = attach-session ]; then
                    exec 3<&0
                    TMUX_BINARY "$@" <&3 &
                    child=$!
                    trap 'kill "$child" 2>/dev/null; wait "$child"; exit' TERM INT
                    wait "$child"
                    exit $?
                fi
                exec TMUX_BINARY "$@"
                SH;
            file_put_contents($launcher, "#!/bin/sh\n" . str_replace('TMUX_BINARY', $binary, $script) . "\n");
            chmod($launcher, 0o700);
            $reader = Server::connect(executable: $launcher, socketPath: $socket, runner: new RevoltRunner());
            try {
                try {
                    $reader->watchOutput($reader->snapshot($end)->sessions()->one(), $end);
                    self::fail('A forked tmux client was mistaken for the direct child.');
                } catch (OutputLost $loss) {
                    self::assertSame('unverified-client', $loss->reason);
                }
                self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
            } finally {
                $reader->close();
                unlink($launcher);
                rmdir($directory);
            }
        });
    }

    public function testDetachHonorsDestroyUnattachedAndLeavesOtherSessionsRunning(): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $target, string $socket, Deadline $end): void {
            $owner->newSession('sentinel', Program::argv('/bin/cat', '-u'), $end);
            $session = $owner->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
            $feed = $owner->watchOutput($session, $end);
            TmuxFixture::command($socket, 'set-option', '-t', $session->id->value, 'destroy-unattached', 'on');
            $feed->close();
            self::assertSame("sentinel\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
            self::assertNull($feed->next($end));
        });
    }

    public function testDashboardDrainsBothPanesAndRedrawsWhileASlowReaderOverflows(): void
    {
        self::withLiveServer(static function (Server $dashboard, SessionTarget $target, string $socket, Deadline $end): void {
            $producer = <<<'PROGRAM'
                $number = (int) fgets(STDIN);
                for ($i = 0; $i < 384; ++$i) {
                    echo str_repeat('.', 4096), "\n";
                    usleep(1800);
                }
                printf("answer=%d\n", 7 * $number);
                fgets(STDIN);
                PROGRAM;
            $calculator = $target->pane->splitHorizontal(Program::argv(PHP_BINARY, '-r', $producer), deadline: $end);
            $snapshot = $dashboard->snapshot($end);
            $session = $snapshot->sessions()->one();
            $watchers = EventLoop::getIdentifiers();
            $fast = $dashboard->watchOutput($session, $end);
            $slow = $dashboard->watchOutput($session, $end);
            $busy = Server::connect(socketPath: $socket, executable: TmuxFixture::executable(), runner: new RevoltRunner());
            $directory = TmuxFixture::privateDirectory();
            $started = $directory . '/started';
            $release = $directory . '/release';
            $screen = new class {
                public bool $redrawing = false;
                public bool $busyEnded = false;
                public int $redraws = 0;
                public int $heartbeats = 0;
                public string $contents = '';
            };
            $timer = EventLoop::repeat(0.04, static function () use ($dashboard, $calculator, $end, $screen): void {
                ++$screen->heartbeats;
                if ($screen->redrawing) {
                    return;
                }
                $screen->redrawing = true;
                try {
                    $row = $dashboard->snapshot($end)->panes()->filter(static fn(Pane $pane): bool => $pane->id->value === $calculator->id->value)->one();
                    $screen->contents = $dashboard->pane($row->ref)->capture(deadline: $end);
                    ++$screen->redraws;
                } finally {
                    $screen->redrawing = false;
                }
            });
            EventLoop::defer(static function () use ($busy, $end, $screen, $started, $release): void {
                try {
                    $busy->raw(['run-shell', 'touch ' . escapeshellarg($started) . '; while [ ! -e ' . escapeshellarg($release) . ' ]; do sleep 0.02; done'], $end);
                } finally {
                    $screen->busyEnded = true;
                }
            });
            try {
                self::until(static fn(): bool => $screen->redraws > 0 && is_file($started), $end);
                self::assertSame('', trim($screen->contents), 'The initial redraw should also run while the feed is quiet.');
                $target->pane->sendText('operator-pane', $end);
                $calculator->sendText('6', $end);
                $calculator->sendKeys(Key::Enter, $end);
                $bytes = 0;
                $tail = '';
                $keyboard = '';
                do {
                    $chunk = $fast->next($end);
                    if ($chunk === null) {
                        self::fail('The fast subscription closed during the producer run.');
                    }
                    if ($chunk->paneId->value === $target->pane->id->value) {
                        $keyboard .= $chunk->bytes;
                    } else {
                        if ($calculator->id->value !== $chunk->paneId->value) {
                            self::fail('Output arrived from outside the two observed panes.');
                        }
                        $bytes += strlen($chunk->bytes);
                        $tail = substr($tail . $chunk->bytes, -64);
                    }
                } while (preg_match('/[\r\n]answer=([0-9]+)\r?\n/', $tail, $answer) !== 1);
                self::assertSame('42', $answer[1]);
                self::assertStringContainsString('operator-pane', $keyboard);
                self::assertGreaterThan(1_048_576, $bytes);
                self::assertGreaterThan(2, $screen->heartbeats);
                self::assertGreaterThan(1, $screen->redraws);
                self::assertFalse($screen->busyEnded, 'The fast reader must progress while the other handle is waiting.');
                try {
                    $slow->next($end);
                    self::fail('The unread queue exceeded its limit without closing.');
                } catch (OutputLost $failure) {
                    self::assertSame('overflow', $failure->reason);
                }
                self::until(static fn(): bool => str_contains($screen->contents, 'answer=42'), $end);
            } finally {
                touch($release);
                EventLoop::cancel($timer);
                self::until(static fn(): bool => $screen->busyEnded && !$screen->redrawing, Deadline::afterSeconds(1));
                $busy->close();
                unlink($release);
                if (is_file($started)) {
                    unlink($started);
                }
                rmdir($directory);
                $slow->close();
                $fast->close();
            }
            self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
            self::assertEqualsCanonicalizing($watchers, EventLoop::getIdentifiers());
        });
    }

    public function testMovedPanesRetainPhysicalIdentityAndLostConnectionsCanReattach(): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $target, string $socket, Deadline $end): void {
            $mover = $target->pane->splitHorizontal(Program::argv('/bin/cat', '-u'), deadline: $end);
            $parking = $owner->newSession('parking', Program::argv('/bin/cat', '-u'), $end);
            $observed = $owner->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
            $feed = $owner->watchOutput($observed, $end);
            $other = $owner->watchOutput($observed, $end);
            try {
                TmuxFixture::command($socket, 'join-pane', '-d', '-s', $mover->id->value, '-t', $parking->pane->id->value);
                TmuxFixture::command($socket, 'join-pane', '-d', '-s', $mover->id->value, '-t', $target->pane->id->value);
                $mover->sendText('returned-pane', $end);
                foreach ([$feed, $other] as $reader) {
                    $seen = '';
                    while (!str_contains($seen, 'returned-pane')) {
                        $chunk = $reader->next($end);
                        self::assertNotNull($chunk);
                        self::assertEquals($mover->id, $chunk->paneId);
                        $seen .= $chunk->bytes;
                    }
                }
                $client = trim(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_name}'));
                TmuxFixture::command($socket, 'detach-client', '-t', $client);
                foreach ([$feed, $other] as $reader) {
                    try {
                        $reader->next($end);
                        self::fail('An unexpected client exit appeared as a clean close.');
                    } catch (OutputLost $failure) {
                        self::assertSame('disconnected', $failure->reason);
                    }
                }
                $observed = $owner->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
                $fresh = $owner->watchOutput($observed, $end);
                try {
                    $mover->sendText('new-epoch', $end);
                    self::assertStringContainsString('new-epoch', self::through($fresh, 'new-epoch', $end));
                } finally {
                    $fresh->close();
                }
            } finally {
                $other->close();
                $feed->close();
            }
            self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
        });
    }

    public function testSixtyFourSubscribersShareOnePayloadAndReleaseTheirSlots(): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $target, string $socket, Deadline $end): void {
            $outside = $owner->snapshot($end)->sessions()->one();
            ObserverWire::withHandle($socket, static function (Server $reader, ObserverWire $wire) use ($owner, $target, $outside, $socket, $end): void {
                $session = $reader->snapshot($end)->sessions()->one();
                $feeds = [];
                try {
                    for ($i = 0; $i < 64; ++$i) {
                        $feeds[] = $reader->watchOutput($session, $end);
                    }
                    try {
                        $owner->watchOutput($outside, $end);
                        self::fail('A second handle exceeded the shared subscription limit.');
                    } catch (OutputLimitExceeded $failure) {
                        self::assertSame(DispatchState::NotStarted, $failure->dispatch);
                    }
                    self::assertSame(1, substr_count(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'), "\n"));
                    $bytes = str_repeat('s', 900_000);
                    $wire->write('%output ' . $target->pane->id->value . ' ' . $bytes . "\n", $end);
                    foreach ($feeds as $feed) {
                        $chunk = $feed->next($end);
                        self::assertNotNull($chunk);
                        self::assertSame($bytes, $chunk->bytes);
                    }
                } finally {
                    foreach ($feeds as $feed) {
                        $feed->close();
                    }
                }
                $fresh = $owner->watchOutput($outside, $end);
                $fresh->close();
                self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
            });
        });
    }

    public function testConnectionOverflowEndsEveryFrozenMembershipAndReleasesItsBudget(): void
    {
        self::withLiveServer(static function (Server $owner, SessionTarget $target, string $socket, Deadline $end): void {
            $parking = $owner->newSession('parking', Program::argv('/bin/cat', '-u'), $end);
            ObserverWire::withHandle($socket, static function (Server $reader, ObserverWire $wire) use ($parking, $target, $socket, $end): void {
                $feeds = $panes = $windows = [];
                try {
                    for ($i = 0; $i < 10; ++$i) {
                        $row = TmuxFixture::command($socket, 'new-window', '-dP', '-F', '#{window_id} #{pane_id}', '-t', $parking->id->value . ':', '/bin/cat', '-u');
                        [$window, $pane] = explode(' ', trim($row));
                        $windows[] = $window;
                        $panes[] = $pane;
                        TmuxFixture::command($socket, 'link-window', '-d', '-s', $window, '-t', $target->id->value . ':5');
                        $session = $reader->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
                        $feeds[] = $reader->watchOutput($session, $end);
                        TmuxFixture::command($socket, 'unlink-window', '-t', $target->id->value . ':5');
                    }
                    foreach ($windows as $i => $window) {
                        TmuxFixture::command($socket, 'link-window', '-d', '-s', $window, '-t', $target->id->value . ':' . ($i + 10));
                    }
                    $pid = trim(TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
                    self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $pid);
                    $process = "/proc/$pid";
                    // Each reader owns fewer than 1 MiB. The distinct pane payloads share an 8 MiB connection.
                    foreach ($panes as $i => $pane) {
                        foreach ($i === 9 ? [200_000, 180_000] : [440_000, 440_000] as $length) {
                            $wire->write("%output $pane " . str_repeat('x', $length) . "\n", $end);
                        }
                    }
                    // The writer can finish before the observer has read the last bytes.
                    self::until(static function () use ($process): bool {
                        clearstatcache(true, $process);

                        return !is_dir($process);
                    }, $end);
                    foreach ($feeds as $feed) {
                        try {
                            $feed->next($end);
                            self::fail('A connection-wide overflow left a subscription readable.');
                        } catch (OutputLost $failure) {
                            self::assertSame('overflow', $failure->reason);
                        }
                    }
                } finally {
                    foreach ($feeds as $feed) {
                        $feed->close();
                    }
                }
                $session = $reader->snapshot($end)->sessions()->filter(static fn(Session $s): bool => $s->name === 'worker')->one();
                $fresh = $reader->watchOutput($session, $end);
                $fresh->close();
                self::assertSame('', TmuxFixture::command($socket, 'list-clients', '-F', '#{client_pid}'));
            });
        });
    }

    /** @param callable(): bool $ready */
    private static function until(callable $ready, Deadline $end): void
    {
        while (!$ready()) {
            $end->check();
            $wait = EventLoop::getSuspension();
            EventLoop::delay(0.005, static fn() => $wait->resume());
            $wait->suspend();
        }
    }

    private static function through(OutputSubscription $feed, string $marker, Deadline $end): string
    {
        $seen = '';
        while (!str_contains($seen, $marker)) {
            $chunk = $feed->next($end);
            self::assertNotNull($chunk);
            $seen .= $chunk->bytes;
        }

        return $seen;
    }

    /** @param callable(Server, SessionTarget, string, Deadline): void $test */
    private static function withLiveServer(callable $test): void
    {
        $end = Deadline::afterSeconds(5);
        $server = Server::createPrivate(TmuxFixture::executable(), $end, runner: new RevoltRunner());
        try {
            $release = trim($server->raw(['display-message', '-p', '#{version}'], $end));
            if (!in_array($release, ['3.7', '3.7a', '3.8'], true)) {
                self::markTestSkipped("Unqualified control release $release.");
            }
            $target = $server->newSession('worker', Program::argv('/bin/cat', '-u'), $end);
            self::assertNotNull($server->socketPath);
            $test($server, $target, $server->socketPath, $end);
        } finally {
            $server->close();
        }
    }
}
