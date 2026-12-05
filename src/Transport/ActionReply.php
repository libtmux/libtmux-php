<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** @internal */
final readonly class ActionReply
{
    public function __construct(public CommandResult $result, public DaemonIdentity $identity) {}
}
