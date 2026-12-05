<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The server cannot establish the observed target's identity. Obtain a new verifiable observation. */
final class UnverifiableTarget extends TransportFailure {}
