<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Transport\CommandRunner;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Endpoint;
use LibTmux\Transport\OwnedDaemon;
use LibTmux\Transport\SymfonyCommandRunner;

final class Server
{
    public readonly ?string $socketPath;
    public readonly string $endpointSource;
    private bool $closed = false;

    private function __construct(
        private readonly Endpoint $endpoint,
        private readonly ?OwnedDaemon $owner = null,
    ) {
        $this->socketPath = $endpoint->socketPath;
        $this->endpointSource = $endpoint->source;
    }

    private function __clone() {}

    public static function connect(
        ?string $socketPath = null,
        ?string $socketName = null,
        string $executable = 'tmux',
    ): self {
        return new self(Endpoint::select($executable, $socketPath, $socketName));
    }

    /** @param (callable(): bool)|null $cancelled */
    public static function createPrivate(
        string $executable = 'tmux',
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
        CommandRunner $runner = new SymfonyCommandRunner(),
    ): self {
        $daemon = OwnedDaemon::start($executable, $deadline ?? Deadline::afterSeconds(5), $cancelled, $runner);

        return new self($daemon->endpoint, $daemon);
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->owner?->close();
            $this->closed = true;
        }
    }
}
