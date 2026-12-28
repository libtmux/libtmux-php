<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Transport\CommandResult;
use Throwable;

/** What happened to one command given to {@link Server::batch()}: its state, with a result or an error. */
final readonly class BatchItem
{
    public function __construct(
        public BatchState $state,
        public ?CommandResult $result = null,
        public ?Throwable $error = null,
    ) {}
}
