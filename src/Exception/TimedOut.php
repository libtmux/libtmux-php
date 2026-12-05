<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The monotonic deadline expired. Inspect the dispatch state before repeating an action. */
final class TimedOut extends TransportFailure {}
