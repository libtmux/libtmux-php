<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;

/** A program and its arguments, run in a pane without a shell. */
final readonly class Program
{
    /**
     * @param non-empty-list<string> $arguments The argument list for tmux. A program without arguments starts through
     *     `/usr/bin/env`.
     */
    private function __construct(public array $arguments) {}

    /**
     * Keep each argument separate when tmux starts a program. Arguments must be free of NUL bytes. An executable with no arguments cannot contain an equals sign.
     *
     * @param string $executable The program to run, as a name to find on `PATH` or a path.
     * @param string ...$arguments Each argument on its own, without shell quoting.
     * @throws InvalidArgumentException An argument contains a NUL byte, the executable is blank, or an
     *     executable without arguments contains an equals sign.
     */
    public static function argv(string $executable, string ...$arguments): self
    {
        Endpoint::validateArgument($executable, 'program executable');
        foreach ($arguments as $argument) {
            if (str_contains($argument, "\0")) {
                throw new InvalidArgumentException('A program argument contains a NUL byte.');
            }
        }
        if ($arguments === []) {
            // tmux interprets a single argument as shell source. env supplies an argv without shell parsing.
            if (str_contains($executable, '=')) {
                throw new InvalidArgumentException('A zero-argument executable name containing "=" is ambiguous for env.');
            }

            return new self(['/usr/bin/env', '--', $executable]);
        }

        return new self([$executable, ...array_values($arguments)]);
    }
}
