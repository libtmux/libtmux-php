<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use LibTmux\Exception\OutputLimitExceeded;

/** @internal A finite command either retains its output or streams it and keeps a diagnostic tail. */
final class CommandOutput
{
    public private(set) string $bytes = '';
    private int $received = 0;

    /** @param (Closure(string): void)|null $consumer */
    public function __construct(
        private readonly string $name,
        private readonly int $limit,
        private readonly int $tail,
        private readonly ?Closure $consumer,
        private readonly ?ProcessScope $scope = null,
    ) {}

    public function receive(string $chunk): void
    {
        $size = strlen($chunk);
        if ($size > $this->limit - $this->received) {
            throw new OutputLimitExceeded("$this->name exceeded its $this->limit-byte limit.", DispatchState::Started);
        }
        $this->received += $size;
        if ($this->consumer === null) {
            $this->scope?->reserveBytes($size, DispatchState::Started);
            $this->bytes .= $chunk;

            return;
        }
        if ($this->tail > 0) {
            $this->scope?->reserveBytes(min($size, $this->tail - strlen($this->bytes)), DispatchState::Started);
            $keep = max(0, $this->tail - $size);
            $this->bytes = ($keep === 0 ? '' : substr($this->bytes, -$keep)) . substr($chunk, -$this->tail);
        }
        ($this->consumer)($chunk);
    }
}
