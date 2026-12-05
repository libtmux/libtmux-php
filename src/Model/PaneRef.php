<?php

declare(strict_types=1);

namespace LibTmux\Model;

final readonly class PaneRef
{
    public function __construct(public PaneId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
