<?php

declare(strict_types=1);

namespace LibTmux\Transport;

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
    ) {
        $this->generation = $marker ?? "borrowed:$pid:$started";
    }

    public function guard(): string
    {
        $condition = '#{&&:#{==:#{version},' . $this->release . '},#{&&:#{==:#{pid},' . $this->pid . '},#{==:#{start_time},' . $this->started . '}}}';

        return $this->marker === null ? $condition : '#{&&:' . $condition . ',#{==:#{' . OwnedDaemon::GENERATION_OPTION . '},' . $this->marker . '}}';
    }
}
