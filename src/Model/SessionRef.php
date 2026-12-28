<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A session observed on a tmux endpoint. It is rejected after another daemon takes over the endpoint. */
final readonly class SessionRef
{
    /**
     * Created by the library. Read it from {@link Session::$ref}.
     *
     * @param SessionId $id The ID of the observed session.
     * @param string $origin A hash of how the server selected its socket. A server that selects another one refuses the
     *     reference.
     * @param string $generation Identifies the tmux daemon that was observed. A replacement daemon has another value.
     * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, the server
     *     refuses the reference.
     */
    public function __construct(public SessionId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
