<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use LibTmux\Transport\DispatchState;

/** The output subscription ended. See {@see self::$reason} for the cause and recovery. */
final class OutputLost extends TransportFailure
{
    /** @internal */
    public function __construct(
        /**
         * Why the output subscription ended. Later reads report the same loss, even after close().
         *
         * - `disconnected` — The control stream ended or its client stopped running.
         * - `overflow` — A reader queue, wire record or shared pending-byte budget exceeded its {@see \LibTmux\OutputSubscription limit}.
         * - `paused` — tmux paused output. A later continue cannot restore the missing interval.
         * - `protocol` — A malformed record or free-form notification, such as a client status message, made the next record boundary uncertain.
         * - `session-changed` — The control client reported a different session.
         * - `unavailable` — The shared observer failed to start. Its initiating caller receives the original failure.
         * - `unverified-client` — The observer could not verify the target or the attached client's identity, session or flags.
         *
         * A session switch can surface as `session-changed` or `unverified-client`, depending
         * on which check detects it first. Future releases may add reasons. Recover from any
         * value by taking a fresh snapshot, capturing the current screen and subscribing again.
         */
        public readonly string $reason,
    ) {
        parent::__construct("The tmux output subscription ended ($reason).", DispatchState::Started);
    }
}
