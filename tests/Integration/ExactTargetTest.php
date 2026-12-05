<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneId;
use LibTmux\Tests\Support\CallbackRunner;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\RevoltRunner;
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
            $weak = $server->snapshot()->panes()->one()->ref;
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'), $server->pane($weak->id)->capture());
            foreach ([
                static fn() => $server->newSession('unproved'),
                static fn() => $server->pane($weak->id)->splitHorizontal(),
                static fn() => $server->pane($weak)->sendText('unproved'),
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
            $strong = $server->snapshot()->panes()->one()->ref;
            self::assertSame($weak->generation, $strong->generation);
            self::assertSame(TmuxFixture::command($path, 'capture-pane', '-p', '-t', '%0'), $server->pane($strong)->capture());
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
}
