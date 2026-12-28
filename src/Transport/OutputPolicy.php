<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use InvalidArgumentException;

/** How much output a command may return, and callbacks that receive the output as it arrives. */
final readonly class OutputPolicy
{
    /**
     * Receives each piece of standard output as it arrives. When null, the result keeps the complete output.
     *
     * @var (Closure(string): void)|null
     */
    public ?Closure $onStdout;

    /**
     * Receives each piece of standard error as it arrives. When null, the result keeps the complete output.
     *
     * @var (Closure(string): void)|null
     */
    public ?Closure $onStderr;

    /**
     * A streamed pipe retains its diagnostic tail. An unstreamed pipe retains its complete output.
     * @param int $stdoutLimit The most bytes of standard output to accept. More throws `OutputLimitExceeded`.
     * @param int $stderrLimit The most bytes of standard error to accept. More throws `OutputLimitExceeded`.
     * @param int $tailBytes How many of the last bytes to keep of a stream that has a callback. 0 keeps none.
     * @param (callable(string): void)|null $onStdout Receives each piece of standard output as it arrives.
     * @param (callable(string): void)|null $onStderr Receives each piece of standard error as it arrives.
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
