<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Program;
use LibTmux\Transport\ProgramGate;
use LibTmux\Transport\SymfonyCommandRunner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ProgramGateTest extends TestCase
{
    #[TestWith(['/bin/sh'])]
    #[TestWith(['/bin/bash'])]
    public function testTheLauncherAddsNothingToTheProgramsOutputOrItsVariables(string $shell): void
    {
        if (!is_executable($shell)) {
            self::markTestSkipped("$shell is not installed.");
        }
        $directory = TmuxFixture::privateDirectory();
        $gate = new ProgramGate($directory . '/job');
        try {
            $gate->prepare(new SymfonyCommandRunner(), Deadline::afterSeconds(10), null);
            $source = 'foreach (["state", "attempts", "marked"] as $name) { echo $name, "=", getenv($name), "\n"; }';
            $launch = $gate->launch(Program::argv(PHP_BINARY, '-n', '-r', $source));
            // bash reads BASH_ENV unless it is called sh.
            self::assertSame(['/bin/sh', '/bin/sh'], [$launch[0], $gate->placeholder()[0]]);
            self::assertTrue(symlink($shell, $directory . '/sh'));
            $launch[0] = $directory . '/sh';
            file_put_contents($directory . '/startup', "echo startup\n");
            $gate->release();
            $program = new Process($launch, env: ['state' => 'CA', 'attempts' => '9', 'marked' => 'yes', 'BASH_ENV' => $directory . '/startup', 'ENV' => $directory . '/startup']);
            $program->mustRun();
            self::assertSame("state=CA\nattempts=9\nmarked=yes\n", $program->getErrorOutput() . $program->getOutput());
        } finally {
            $gate->close();
            @unlink($directory . '/sh');
            @unlink($directory . '/startup');
            rmdir($directory);
        }
    }
}
