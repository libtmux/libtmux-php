<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;

/** @internal */
final readonly class DaemonIdentity
{
    public string $generation;

    public function __construct(
        public string $release,
        public string $origin,
        public string $pid,
        public string $started,
        public ?string $marker,
        public ?SocketLease $lease = null,
    ) {
        $this->generation = $marker ?? "borrowed:$pid:$started";
    }

    public function paneRef(PaneId $id): PaneRef
    {
        return new PaneRef($id, $this->origin, $this->generation, $this->lease?->id);
    }

    public function sameDaemon(self $other): bool
    {
        return $this->release === $other->release && $this->pid === $other->pid
            && $this->started === $other->started && $this->marker === $other->marker;
    }

    public function guard(): string
    {
        $condition = '#{&&:#{==:#{version},' . $this->release . '},#{&&:#{==:#{pid},' . $this->pid . '},#{==:#{start_time},' . $this->started . '}}}';

        return $this->marker === null ? $condition : '#{&&:' . $condition . ',#{==:#{' . OwnedDaemon::GENERATION_OPTION . '},' . $this->marker . '}}';
    }
}
