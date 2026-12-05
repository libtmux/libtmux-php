<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The client or daemon release is below the supported floor. */
final class UnsupportedVersion extends TransportFailure {}
