<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The requested native field was omitted from this observation. Capture it in a new snapshot. */
final class UnloadedField extends RuntimeException {}
