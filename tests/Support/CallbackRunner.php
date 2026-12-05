<?php

declare(strict_types=1);

namespace LibTmux\Tests\Support;

use Closure;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\CommandRunner;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;

final readonly class CallbackRunner implements CommandRunner
{
    /** @param Closure(non-empty-list<string>, Deadline, array<string, string|false>, string, (callable(): bool)|null, OutputPolicy): CommandResult $callback */
    public function __construct(private Closure $callback) {}

    public function run(array $argv, Deadline $deadline, array $environment = [], string $stdin = '', ?callable $cancelled = null, OutputPolicy $output = new OutputPolicy()): CommandResult
    {
        return ($this->callback)($argv, $deadline, $environment, $stdin, $cancelled, $output);
    }
}
