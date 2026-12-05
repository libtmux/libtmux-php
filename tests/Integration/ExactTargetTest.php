<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneId;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\RevoltRunner;
use LibTmux\Transport\SyncCommandRunner;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use Closure;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ExactTargetTest extends TestCase
{
    public function testOwnedAndBorrowedIdentities(): void
    {
        $binary = TmuxFixture::executable();
        $owner = Server::createPrivate($binary);
        self::assertNotNull($owner->socketPath);
        $other = Server::createPrivate($binary);
        $borrower = Server::connect(socketPath: $owner->socketPath, executable: $binary);
        try {
            TmuxFixture::command($owner->socketPath, 'new-session', '-d', '-s', 'first', 'cat', '-u');
            $pane = $owner->snapshot()->panes()->one();
            self::assertSame($owner->pane($pane->id)->capture(), $owner->pane($pane->ref)->capture());
            try {
                $other->pane($pane->ref);
                self::fail('Accepted a reference from another origin.');
            } catch (WrongOrigin $error) {
                self::assertStringContainsString('another endpoint', $error->getMessage());
            }
            $snapshot = $borrower->snapshot();
            $borrowedPane = $snapshot->panes()->one();
            self::assertSame($owner->pane($pane->id)->capture(), $borrower->pane($borrowedPane->ref)->capture());
            self::assertNotNull($borrowedPane->ref->leaseId);
            self::assertSame($borrowedPane->ref->leaseId, $snapshot->sessions()->one()->ref->leaseId);
            $this->expectException(TargetGone::class);
            $owner->pane(new PaneId('%999999'))->capture();
        } finally {
            $borrower->close();
            $other->close();
            $owner->close();
        }
    }

    public function testObservedWindowLinkRejectsEitherForeignOrigin(): void
    {
        $binary = TmuxFixture::executable();
        $native = new SyncCommandRunner();
        $state = new class {
            public int $calls = 0;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $state): CommandResult {
            ++$state->calls;

            return $native->run($argv, $deadline, $env, $stdin, $cancelled, $output);
        });
        $origin = Server::createPrivate($binary);
        $other = null;
        try {
            $other = Server::createPrivate($binary, runner: $runner);
            self::assertNotNull($origin->socketPath);
            self::assertNotNull($other->socketPath);
            $origin->newSession('origin', Program::argv('cat', '-u'));
            $other->newSession('other', Program::argv('cat', '-u'));
            $foreign = $origin->snapshot();
            $local = $other->snapshot();
            $foreignWindow = $foreign->windows()->one();
            $foreignSession = $foreign->sessions()->one();
            $localWindow = $local->windows()->one();
            $localSession = $local->sessions()->one();
            self::assertSame("$0:0 @0\n", self::listWindowLinks($origin->socketPath));
            self::assertSame("$0:0 @0\n", self::listWindowLinks($other->socketPath));
            $calls = $state->calls;
            foreach ([[$foreignWindow->ref, $localSession->ref], [$localWindow->ref, $foreignSession->ref]] as [$window, $session]) {
                try {
                    $other->linkObservedWindow($window, $session, 7);
                    self::fail('A link accepted a reference from another endpoint.');
                } catch (WrongOrigin) {
                    self::assertSame($calls, $state->calls);
                }
            }
            self::assertSame("$0:0 @0\n", self::listWindowLinks($origin->socketPath));
            self::assertSame("$0:0 @0\n", self::listWindowLinks($other->socketPath));
        } finally {
            $other?->close();
            $origin->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWindowLinkUsesOnePinnedAdmissionAndNativeIndexRules(bool $borrow): void
    {
        $binary = TmuxFixture::executable();
        $native = new SyncCommandRunner();
        $traffic = new class {
            /** @var list<non-empty-list<string>> */
            public array $commands = [];
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($native, $traffic): CommandResult {
            $traffic->commands[] = $argv;

            return $native->run($argv, $deadline, $env, $stdin, $cancelled, $output);
        });
        $owner = Server::createPrivate($binary, runner: $runner);
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $server = $borrow ? Server::connect(socketPath: $path, executable: $binary, runner: $runner) : $owner;
        try {
            $first = $owner->newSession('a-first', Program::argv('cat', '-u'));
            $second = $owner->newSession('b-second', Program::argv('cat', '-u'));
            $snapshot = $server->snapshot();
            $window = $snapshot->sessionById($first->id)->windowLinks()->one()->window();
            $session = $snapshot->sessionById($second->id);
            self::assertSame($window->id, $window->ref->id);
            self::assertSame($snapshot->origin, $window->ref->origin);
            self::assertSame($snapshot->generation, $window->ref->generation);
            self::assertNotNull($window->ref->leaseId);
            self::assertSame($session->ref->leaseId, $window->ref->leaseId);

            $before = count($traffic->commands);
            $deadline = Deadline::afterSeconds(5);
            $cancelled = static fn(): bool => false;
            $server->linkObservedWindow(window: $window->ref, session: $session->ref, index: 7, deadline: $deadline, cancelled: $cancelled);
            $commands = array_slice($traffic->commands, $before);
            self::assertSame(['run-shell', 'if-shell'], array_column($commands, 5));
            $alias = $commands[0][4] ?? null;
            self::assertNotNull($alias);
            self::assertSame($alias, $commands[1][4] ?? null);
            self::assertNotSame($path, $alias);
            self::assertSame("$0:0 @0\n$1:0 @1\n$1:7 @0\n", self::listWindowLinks($path));

            $server->linkWindow(window: $window->id, session: $session->id, index: 8, deadline: $deadline, cancelled: $cancelled);
            $links = "$0:0 @0\n$1:0 @1\n$1:7 @0\n$1:8 @0\n";
            self::assertSame($links, self::listWindowLinks($path));
            try {
                $server->linkObservedWindow($window->ref, $session->ref, 0);
                self::fail('A link replaced an occupied index.');
            } catch (CommandFailed $failure) {
                self::assertSame(DispatchState::Replied, $failure->dispatch);
                self::assertSame($links, self::listWindowLinks($path));
            }
            $updated = $server->snapshot();
            $occurrences = $updated->sessionById($session->id)->windowLinks()->toArray();
            self::assertCount(2, $updated->windows());
            self::assertSame($occurrences[1]->window(), $occurrences[2]->window());
        } finally {
            $server->close();
            $owner->close();
        }
    }

    /** @param class-string<SymfonyCommandRunner|RevoltRunner> $driver */
    #[TestWith([SymfonyCommandRunner::class])]
    #[TestWith([RevoltRunner::class])]
    public function testBorrowedCreationAndNumericSplitReturnUsableExactPanes(string $driver): void
    {
        $runner = new $driver();
        $owner = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $server = Server::connect(socketPath: $path, executable: TmuxFixture::executable(), runner: $runner);
        try {
            $session = $server->newSession('borrowed', Program::argv('cat', '-u'));
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'), $session->pane->capture());
            $split = $server->pane(new PaneId('%0'))->splitHorizontal(Program::argv('cat', '-u'));
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%1'), $split->capture());
            $server->close();
            self::assertSame("$0\n", TmuxFixture::command($path, 'list-sessions', '-F', '#{session_id}'));
            self::assertSame("%0\n%1\n", TmuxFixture::command($path, 'list-panes', '-a', '-F', '#{pane_id}'));
        } finally {
            $server->close();
            $owner->close();
        }
    }

    /** @param class-string<SymfonyCommandRunner|RevoltRunner> $driver */
    #[TestWith(['symlink', SymfonyCommandRunner::class])]
    #[TestWith(['symlink', RevoltRunner::class])]
    #[TestWith(['directory', SymfonyCommandRunner::class])]
    #[TestWith(['directory', RevoltRunner::class])]
    public function testUnpinnableTargetsRefuseBeforeCreatingASessionOrSplitting(string $cause, string $driver): void
    {
        $runner = new $driver();
        $owner = Server::createPrivate(TmuxFixture::executable(), runner: $runner);
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $directory = TmuxFixture::privateDirectory();
        $name = $directory . '/socket';
        $server = Server::connect(socketPath: $name, executable: TmuxFixture::executable(), runner: $runner);
        try {
            $owner->newSession('existing', Program::argv('cat', '-u'));
            if ($cause === 'symlink') {
                symlink($path, $name);
            } else {
                link($path, $name);
                chmod($directory, 0o777);
            }
            $weakSnapshot = $server->snapshot();
            $weak = $weakSnapshot->panes()->one()->ref;
            $weakWindow = $weakSnapshot->windows()->one()->ref;
            $weakSession = $weakSnapshot->sessions()->one()->ref;
            self::assertNull($weakWindow->leaseId);
            self::assertNull($weakSession->leaseId);
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'), $server->pane($weak->id)->capture());
            foreach ([
                static fn() => $server->newSession('unproved'),
                static fn() => $server->pane($weak->id)->splitHorizontal(),
                static fn() => $server->pane($weak)->sendText('unproved'),
                static fn() => $server->linkObservedWindow($weakWindow, $weakSession, 7),
            ] as $mutate) {
                try {
                    $mutate();
                    self::fail('An unpinnable target permitted a mutation.');
                } catch (UnverifiableTarget) {
                    self::assertSame("$0/%0\n", TmuxFixture::command($path, 'list-panes', '-a', '-F', '#{session_id}/#{pane_id}'));
                }
            }

            chmod($directory, 0o700);
            if ($cause === 'symlink') {
                unlink($name);
                link($path, $name);
            }
            $strongSnapshot = $server->snapshot();
            $strong = $strongSnapshot->panes()->one()->ref;
            self::assertSame($weak->generation, $strong->generation);
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'), $server->pane($strong)->capture());
            foreach ([
                [$weakWindow, $strongSnapshot->sessions()->one()->ref],
                [$strongSnapshot->windows()->one()->ref, $weakSession],
            ] as [$window, $session]) {
                try {
                    $server->linkObservedWindow($window, $session, 7);
                    self::fail('A later observation upgraded an unverified reference.');
                } catch (UnverifiableTarget) {
                    self::assertSame("$0:0 @0\n", self::listWindowLinks($path));
                }
            }
            $this->expectException(UnverifiableTarget::class);
            $server->pane($weak)->sendText('late upgrade');
        } finally {
            $server->close();
            chmod($directory, 0o700);
            unlink($name);
            rmdir($directory);
            $owner->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExactDispatchUsesTheObservedSocketWhileItsPublishedPathIsReplaced(bool $borrow): void
    {
        $binary = TmuxFixture::executable();
        $original = $replacement = $server = null;
        $swap = new class {
            public ?Closure $replace = null;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $policy) use ($swap): CommandResult {
            $command = $argv[count($argv) - 2] ?? '';
            if ($swap->replace !== null && str_starts_with($command, CommandEncoding::branch(['send-keys']) . ' ')) {
                ($swap->replace)();
                $swap->replace = null;
            }

            return (new SymfonyCommandRunner())->run($argv, $deadline, $env, $stdin, $cancelled, $policy);
        });
        try {
            $original = Server::createPrivate($binary, runner: $runner);
            $replacement = Server::createPrivate($binary);
            $path = $original->socketPath;
            $other = $replacement->socketPath;
            self::assertNotNull($path);
            self::assertNotNull($other);
            $server = $borrow ? Server::connect(socketPath: $path, executable: $binary, runner: $runner) : $original;
            $original->newSession('original', Program::argv('cat', '-u'));
            $replacement->newSession('replacement', Program::argv('cat', '-u'));
            $ref = $server->snapshot()->panes()->one()->ref;
            $swap->replace = static function () use ($path, $other): void {
                rename($path, $path . '.previous');
                link($other, $path);
            };
            $server->pane($ref)->sendText('original-only');
            self::assertStringContainsString('original-only', TmuxFixture::command($path . '.previous', 'capture-pane', '-p', '-t', '%0'));
            self::assertStringNotContainsString('original-only', TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'));
            try {
                $server->pane($ref)->sendText('stale');
                self::fail('A displaced socket kept the old observation fresh.');
            } catch (StaleReference) {
                self::assertStringNotContainsString('stale', TmuxFixture::command($other, 'capture-pane', '-p', '-t', '%0'));
            }
        } finally {
            $server?->close();
            $original?->close();
            $replacement?->close();
            if (isset($path) && file_exists($path . '.previous')) {
                unlink($path . '.previous');
                if (file_exists($path)) {
                    unlink($path);
                }
                rmdir(dirname($path));
            }
        }
    }

    public function testObservedWindowLinkStaysPinnedDuringReplacementAndRefusesOldReferences(): void
    {
        $binary = TmuxFixture::executable();
        $native = new SyncCommandRunner();
        $swap = new class {
            public ?Closure $replace = null;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $policy) use ($native, $swap): CommandResult {
            $command = $argv[count($argv) - 2];
            if ($swap->replace !== null && str_starts_with($command, CommandEncoding::branch(['link-window']) . ' ')) {
                ($swap->replace)();
                $swap->replace = null;
            }

            return $native->run($argv, $deadline, $env, $stdin, $cancelled, $policy);
        });
        $original = $replacement = $borrower = null;
        try {
            $original = Server::createPrivate($binary);
            $replacement = Server::createPrivate($binary);
            $path = $original->socketPath;
            $other = $replacement->socketPath;
            self::assertNotNull($path);
            self::assertNotNull($other);
            $previous = $path . '.previous';
            $borrower = Server::connect(socketPath: $path, executable: $binary, runner: $runner);
            $original->newSession('original', Program::argv('cat', '-u'));
            $replacement->newSession('replacement', Program::argv('cat', '-u'));
            $snapshot = $borrower->snapshot();
            $oldWindow = $snapshot->windows()->one()->ref;
            $oldSession = $snapshot->sessions()->one()->ref;
            self::assertSame("$0:0 @0\n", self::listWindowLinks($path));
            self::assertSame("$0:0 @0\n", self::listWindowLinks($other));
            $swap->replace = static function () use ($path, $other, $previous): void {
                self::assertTrue(rename($path, $previous));
                self::assertTrue(link($other, $path));
            };

            $borrower->linkObservedWindow($oldWindow, $oldSession, 7);
            self::assertNull($swap->replace);
            self::assertSame("$0:0 @0\n$0:7 @0\n", self::listWindowLinks($previous));
            self::assertSame("$0:0 @0\n", self::listWindowLinks($other));

            $fresh = $borrower->snapshot();
            $window = $fresh->windows()->one()->ref;
            $session = $fresh->sessions()->one()->ref;
            self::assertSame($oldWindow->origin, $window->origin);
            self::assertNotSame($oldWindow->generation, $window->generation);
            self::assertNotSame($oldWindow->leaseId, $window->leaseId);
            self::assertSame($oldWindow->id->value, $window->id->value);
            self::assertSame($oldSession->id->value, $session->id->value);
            foreach ([[$oldWindow, $oldSession], [$oldWindow, $session], [$window, $oldSession]] as [$source, $destination]) {
                try {
                    $borrower->linkObservedWindow($source, $destination, 8);
                    self::fail('An old reference reached the replacement socket.');
                } catch (StaleReference) {
                    self::assertSame("$0:0 @0\n", self::listWindowLinks($other));
                }
            }
        } finally {
            $borrower?->close();
            if (isset($path, $previous) && file_exists($previous)) {
                rename($previous, $path);
            }
            $original?->close();
            $replacement?->close();
        }
    }

    #[TestWith(['named'])]
    #[TestWith(['native'])]
    #[TestWith(['default'])]
    public function testDiscoversTheSelectedSocketBeforeBorrowedCreation(string $selector): void
    {
        $name = $selector === 'default' ? 'default' : 'socket "quote" $value \\ tail';
        TmuxFixture::withNamedServer(static function (string $socket, array $environment) use ($selector, $name): void {
            $saved = getenv();
            $server = null;
            try {
                putenv('TMUX_TMPDIR=' . $environment['TMUX_TMPDIR']);
                putenv('LIBTMUX_TEST_SANDBOX=' . $environment['LIBTMUX_TEST_SANDBOX']);
                TmuxFixture::requireNamedSandbox($environment);
                if ($selector === 'native') {
                    $pid = trim(TmuxFixture::command($socket, 'display-message', '-p', '#{pid}'));
                    putenv("TMUX=$socket,$pid,0");
                }
                $server = Server::connect(socketName: $selector === 'named' ? $name : null, executable: TmuxFixture::executable());
                $session = $server->newSession('named', Program::argv('cat', '-u'));
                self::assertSame(TmuxFixture::command($socket, 'capture-pane', '-p', '-t', '%0'), $session->pane->capture());
                self::assertSame("$0\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_id}'));
            } finally {
                $server?->close();
                foreach (['TMUX_TMPDIR', 'LIBTMUX_TEST_SANDBOX', 'TMUX'] as $key) {
                    putenv(isset($saved[$key]) ? "$key=" . $saved[$key] : $key);
                }
            }
        }, $name);
    }

    public function testRelativeSocketAndClientPathsStayAtTheConnectionDirectory(): void
    {
        $owner = Server::createPrivate(TmuxFixture::executable());
        self::assertNotNull($owner->socketPath);
        $directory = TmuxFixture::privateDirectory();
        $cwd = getcwd();
        self::assertIsString($cwd);
        $borrower = null;
        try {
            link($owner->socketPath, $directory . '/socket space');
            file_put_contents($directory . '/client', "#!/bin/sh\nexec " . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n");
            chmod($directory . '/client', 0o700);
            chdir($directory);
            $borrower = Server::connect(socketPath: 'socket space', executable: './client');
            chdir($cwd);
            $pane = $borrower->newSession('relative', Program::argv('cat', '-u'))->pane;
            self::assertSame(TmuxFixture::command($owner->socketPath, 'capture-pane', '-p', '-t', '%0'), $pane->capture());
        } finally {
            chdir($cwd);
            $borrower?->close();
            $owner->close();
            unlink($directory . '/socket space');
            unlink($directory . '/client');
            rmdir($directory);
        }
    }

    public function testCrossDeviceBorrowUsesAPrivateLinkOnTheSocketFilesystem(): void
    {
        $other = @stat('/dev/shm');
        $temp = stat(sys_get_temp_dir());
        if ($other === false || $temp === false || $other['dev'] === $temp['dev'] || !is_writable('/dev/shm')) {
            self::markTestSkipped('Requires a writable second filesystem for a native tmux socket.');
        }
        TmuxFixture::withNamedServer(static function (string $socket): void {
            $server = Server::connect(socketPath: $socket, executable: TmuxFixture::executable());
            $parent = dirname($socket);
            try {
                $pane = $server->newSession('first', Program::argv('cat', '-u'))->pane;
                self::assertSame(TmuxFixture::command($socket, 'capture-pane', '-p', '-t', '%0'), $pane->capture());
                $directories = glob($parent . '/*', GLOB_ONLYDIR);
                self::assertIsArray($directories);
                self::assertCount(1, $directories);
                self::assertSame(0o700, fileperms($directories[0]) & 0o777);
                $server->close();
                self::assertDirectoryDoesNotExist($directories[0]);

                chmod($parent, 0o500);
                if (is_writable($parent)) {
                    return;
                }
                $reader = Server::connect(socketPath: $socket, executable: TmuxFixture::executable());
                try {
                    $weak = $reader->snapshot()->panes()->one();
                    self::assertNull($weak->ref->leaseId);
                    try {
                        $reader->pane($weak->id)->splitHorizontal();
                        self::fail('A split ran without a writable same-filesystem directory.');
                    } catch (UnverifiableTarget) {
                        self::assertSame("%0\n", TmuxFixture::command($socket, 'list-panes', '-a', '-F', '#{pane_id}'));
                    }
                } finally {
                    $reader->close();
                }
            } finally {
                chmod($parent, 0o700);
                $server->close();
            }
        }, parent: '/dev/shm');
    }

    public function testBorrowerClosePreservesAForeignSocketAtItsLeasePath(): void
    {
        $owner = Server::createPrivate(TmuxFixture::executable());
        $foreign = Server::createPrivate(TmuxFixture::executable());
        $socket = $owner->socketPath;
        $other = $foreign->socketPath;
        self::assertNotNull($socket);
        self::assertNotNull($other);
        $dispatched = new class {
            public ?string $socket = null;
        };
        $runner = new CallbackRunner(static function (array $argv, Deadline $deadline, array $env, string $stdin, ?callable $cancelled, OutputPolicy $output) use ($dispatched): CommandResult {
            if (in_array('if-shell', $argv, true)) {
                $dispatched->socket = $argv[4] ?? null;
            }

            return (new SymfonyCommandRunner())->run($argv, $deadline, $env, $stdin, $cancelled, $output);
        });
        $borrower = Server::connect(socketPath: $socket, executable: TmuxFixture::executable(), runner: $runner);
        $alias = null;
        try {
            $borrower->newSession('borrowed', Program::argv('cat', '-u'))->pane->capture();
            $alias = $dispatched->socket;
            self::assertNotNull($alias);
            self::assertNotSame($socket, $alias);
            self::assertSame(fileinode($socket), fileinode($alias));
            unlink($alias);
            link($other, $alias);
            $borrower->close();
            self::assertSame(TmuxFixture::command($other, 'display-message', '-p', '#{pid}'), TmuxFixture::command($alias, 'display-message', '-p', '#{pid}'));
            self::assertSame("borrowed\n", TmuxFixture::command($socket, 'list-sessions', '-F', '#{session_name}'));
        } finally {
            $borrower->close();
            if ($alias !== null && $alias !== $socket && file_exists($alias)) {
                unlink($alias);
                rmdir(dirname($alias));
            }
            $foreign->close();
            $owner->close();
        }
    }

    public function testReplacementReusesIdAndPreservesSentinel(): void
    {
        $binary = TmuxFixture::executable();
        $owner = Server::createPrivate($binary);
        $path = $owner->socketPath;
        self::assertNotNull($path);
        $replacement = new Process([$binary, '-D', '-f', '/dev/null', '-S', $path], env: TmuxFixture::environment(), timeout: null);
        try {
            TmuxFixture::command($path, 'new-session', '-d', '-s', 'original', 'cat', '-u');
            $ref = $owner->snapshot()->panes()->one()->ref;
            self::assertSame('%0', $ref->id->value);
            self::assertTrue(unlink($path));
            $replacement->start();
            $end = hrtime(true) + 3_000_000_000;
            do {
                clearstatcache(true, $path);
                if (file_exists($path)) {
                    break;
                }
                usleep(1000);
            } while ($replacement->isRunning() && hrtime(true) < $end);
            self::assertSame("%0\n", TmuxFixture::command($path, 'new-session', '-d', '-P', '-F', '#{pane_id}', '-s', 'replacement', 'cat', '-u'));
            TmuxFixture::command($path, 'select-pane', '-t', '%0', '-T', 'untouched');
            $before = TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0');
            try {
                $owner->pane($ref)->sendText('stale input');
                self::fail('The old reference reached the replacement pane.');
            } catch (StaleReference $failure) {
                self::assertStringContainsString('generation', $failure->getMessage());
            }
            self::assertSame("untouched\n", TmuxFixture::command($path, 'display-message', '-p', '-t', '%0', '#{pane_title}'));
            self::assertSame($before, TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'));
            $owner->close();
            self::assertTrue($replacement->isRunning());
        } finally {
            $owner->close();
            $replacement->stop(0.25);
            clearstatcache(true, $path);
            if (file_exists($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            }
        }
    }

    private static function listWindowLinks(string $socket): string
    {
        return TmuxFixture::command($socket, 'list-windows', '-a', '-F', '#{session_id}:#{window_index} #{window_id}');
    }
}
