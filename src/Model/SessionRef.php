<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class SessionRef
{
    public function __construct(public SessionId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
