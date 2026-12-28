<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Transport\CommandResult;
use Throwable;

/** What happened to one command given to {@link Server::batch()}: its state, with a result or an error. */
final readonly class BatchItem
{
    /**
     * Created by {@link Server::batch()}.
     *
     * @param BatchState $state How far the command got.
     * @param ?CommandResult $result The reply of a completed command. Null for every other state.
     * @param ?Throwable $error Why the command did not complete. Null for a completed command, and for the commands
     *     that were skipped after the batch stopped.
     */
    public function __construct(
        public BatchState $state,
        public ?CommandResult $result = null,
        public ?Throwable $error = null,
    ) {}
}
