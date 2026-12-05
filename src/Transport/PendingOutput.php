<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\OutputChunk;

/** @internal A single charged payload shared by the subscribers that still have it queued. */
final readonly class PendingOutput
{
    public function __construct(private ControlConnection $connection, public OutputChunk $chunk)
    {
        $connection->reserve(strlen($chunk->bytes));
    }

    public function __destruct()
    {
        $this->connection->release(strlen($this->chunk->bytes));
    }
}
