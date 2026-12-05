<?php

declare(strict_types=1);

namespace LibTmux\Tests\Support;

use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\RevoltRunner;
use RuntimeException;

/** Write a chosen record boundary into a real control client's Linux stdout pipe. */
final readonly class ObserverWire
{
    private function __construct(private string $pipeName, private RevoltRunner $writer) {}

    /** @param callable(Server, self): void $exercise */
    public static function withHandle(string $socket, callable $exercise): void
    {
        $directory = TmuxFixture::privateDirectory();
        $launcher = $directory . '/tmux';
        $pipeName = $directory . '/stdout';
        file_put_contents($launcher, "#!/bin/sh\n" . 'if [ "$5" = -C ]; then exec 9>&1; readlink /proc/$$/fd/9 > '
            . escapeshellarg($pipeName) . "; exec 9>&-; fi\nexec " . escapeshellarg(TmuxFixture::executable()) . ' "$@"' . "\n");
        chmod($launcher, 0o700);
        $reader = Server::connect(executable: $launcher, socketPath: $socket, runner: new RevoltRunner());
        try {
            $exercise($reader, new self($pipeName, new RevoltRunner()));
        } finally {
            $reader->close();
            if (is_file($pipeName)) {
                unlink($pipeName);
            }
            unlink($launcher);
            rmdir($directory);
        }
    }

    public function write(string $bytes, Deadline $end): void
    {
        $name = trim((string) file_get_contents($this->pipeName));
        $pipes = array_values(array_filter(glob('/proc/self/fd/*') ?: [], static fn(string $path): bool => @readlink($path) === $name));
        if (!preg_match('/\Apipe:\[[0-9]+]\z/', $name) || count($pipes) !== 1) {
            throw new RuntimeException('Cannot identify the live control client stdout.');
        }
        $path = '/proc/' . getmypid() . '/fd/' . basename($pipes[0]);
        $result = $this->writer->run(['/bin/sh', '-c', 'exec cat > "$1"', 'write-frame', $path], $end, stdin: $bytes);
        if ($result->exitCode !== 0 || $result->terminationSignal !== null) {
            throw new RuntimeException('The fixture failed to write the control record.');
        }
    }
}
