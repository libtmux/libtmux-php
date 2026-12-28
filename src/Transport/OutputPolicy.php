<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use InvalidArgumentException;

/** How much output a command may return, and callbacks that receive the output as it arrives. */
final readonly class OutputPolicy
{
    /** @var (Closure(string): void)|null */
    public ?Closure $onStdout;

    /** @var (Closure(string): void)|null */
    public ?Closure $onStderr;

    /**
     * A streamed pipe retains its diagnostic tail. An unstreamed pipe retains its complete output.
     * @param (callable(string): void)|null $onStdout
     * @param (callable(string): void)|null $onStderr
     */
    public function __construct(
        public int $stdoutLimit = 8_388_608,
        public int $stderrLimit = 65_536,
        public int $tailBytes = 4096,
        ?callable $onStdout = null,
        ?callable $onStderr = null,
    ) {
        if (min($stdoutLimit, $stderrLimit, $tailBytes) < 0) {
            throw new InvalidArgumentException('Output limits must be nonnegative.');
        }
        $this->onStdout = $onStdout === null ? null : Closure::fromCallable($onStdout);
        $this->onStderr = $onStderr === null ? null : Closure::fromCallable($onStderr);
    }
}
