<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A session observed on a tmux endpoint. It is rejected after another daemon takes over the endpoint. */
final readonly class SessionRef
{
    public function __construct(public SessionId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
