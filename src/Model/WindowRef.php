<?php

declare(strict_types=1);

namespace LibTmux\Model;

/** A physical window observed on a tmux endpoint. */
final readonly class WindowRef
{
    /**
     * Created by the library. Read it from {@link Window::$ref}.
     *
     * @param WindowId $id The ID of the observed window.
     * @param string $origin A hash of how the server selected its socket. A server that selects another one refuses the
     *     reference.
     * @param string $generation Identifies the tmux daemon that was observed. A replacement daemon has another value.
     * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, the server
     *     refuses the reference.
     */
    public function __construct(public WindowId $id, public string $origin, public string $generation, public ?string $leaseId = null) {}
}
