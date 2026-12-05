<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The job closed before it collected a terminal result. */
final class ProgramClosed extends RuntimeException {}
