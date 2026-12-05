<?php

declare(strict_types=1);

namespace LibTmux\Tests\Integration;

use LibTmux\Exception\UnsupportedVersion;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[Group('unsupported-daemon')]
final class AdmissionRejectionTest extends TestCase
{
    public function testChecksTheRealExecutableBeforeCreatingAPrivateDaemon(): void
    {
        $this->expectException(UnsupportedVersion::class);
        $this->expectExceptionMessage("found '3.3'");
        Server::createPrivate(executable: TmuxFixture::executable());
    }

    public function testMixedClientsAndReplacementsUseEachConnectedDaemonsRelease(): void
    {
        $old = TmuxFixture::executable();
        $modern = getenv('LIBTMUX_TEST_OTHER_TMUX');
        $floor = getenv('LIBTMUX_TEST_FLOOR_TMUX');
        self::assertIsString($modern, 'Set LIBTMUX_TEST_OTHER_TMUX to a 3.8 client.');
        self::assertIsString($floor, 'Set LIBTMUX_TEST_FLOOR_TMUX to a 3.3a daemon.');
        self::assertNotSame('', trim($modern));
        self::assertNotSame('', trim($floor));
        $directory = TmuxFixture::privateDirectory();
        $socket = $directory . '/s';
        $daemon = self::start($floor, $socket);
        try {
            // Both independently built clients can submit qualified operations to a 3.3a daemon.
            $oldClient = Server::connect(socketPath: $socket, executable: $old);
            $release = $oldClient->raw(['display-message', '-p', '#{version}']);
            self::assertSame("3.3a\n", $release);
            fwrite(STDOUT, "Admitted daemon " . $release);
            $newClient = Server::connect(socketPath: $socket, executable: $modern);
            $oldClient->raw(['set-option', '-g', '@sentinel', 'modern']);
            self::assertSame("modern\n", $newClient->raw(['show-options', '-gqv', '@sentinel']));

            $daemon->stop(0.25);
            $daemon = self::start($old, $socket);
            TmuxFixture::command($socket, 'new-session', '-d');
            $release = TmuxFixture::command($socket, 'display-message', '-p', '#{version}');
            self::assertSame("3.3\n", $release);
            fwrite(STDOUT, "Below-floor replacement daemon " . $release);
            TmuxFixture::command($socket, 'set-option', '-g', '@sentinel', 'untouched');
            TmuxFixture::command($socket, 'set-hook', '-g', 'after-display-message', 'set-option -g @hook yes');
            foreach ([$oldClient, $newClient] as $handle) {
                try {
                    $handle->raw(['set-option', '-g', '@sentinel', 'replaced']);
                    self::fail('The replacement inherited a supported daemon release.');
                } catch (UnsupportedVersion $failure) {
                    self::assertStringContainsString("found '3.3'", $failure->getMessage());
                }
                self::assertSame("untouched\n", TmuxFixture::command($socket, 'show-options', '-gqv', '@sentinel'));
                self::assertSame('', TmuxFixture::command($socket, 'show-options', '-gqv', '@hook'));
            }
            try {
                Server::connect(socketPath: $socket, executable: $modern)->raw(['list-sessions']);
                self::fail('A newer client admitted the below-floor daemon.');
            } catch (UnsupportedVersion $failure) {
                self::assertStringContainsString("found '3.3'", $failure->getMessage());
            }
            TmuxFixture::command($socket, 'display-message', '-p', 'positive control');
            self::assertSame("yes\n", TmuxFixture::command($socket, 'show-options', '-gqv', '@hook'));
            $oldClient->close();
            $newClient->close();
            self::assertTrue($daemon->isRunning());
        } finally {
            $daemon->stop(0.25);
            if (file_exists($socket)) {
                unlink($socket);
            }
            rmdir($directory);
        }
    }

    private static function start(string $binary, string $socket): Process
    {
        $daemon = new Process([$binary, '-u', '-D', '-f', '/dev/null', '-S', $socket], env: TmuxFixture::environment(), timeout: null);
        $daemon->disableOutput();
        $daemon->start();
        try {
            $deadline = Deadline::afterSeconds(3);
            do {
                $deadline->check();
                $probe = new Process([$binary, '-u', '-N', '-S', $socket, 'show-options', '-gqv', '@ready'], env: TmuxFixture::environment(), timeout: 1);
                if ($probe->run() === 0) {
                    return $daemon;
                }
                usleep(1_000);
            } while ($daemon->isRunning());
            self::fail('The external tmux daemon exited before it was ready.');
        } catch (\Throwable $error) {
            $daemon->stop(0.25);
            throw $error;
        }
    }
}
