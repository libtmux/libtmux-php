<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The reference belongs to a different endpoint. Use the originating server. */
final class WrongOrigin extends TransportFailure {}
