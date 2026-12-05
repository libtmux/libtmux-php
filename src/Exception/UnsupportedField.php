<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The captured tmux release predates the requested native field. */
final class UnsupportedField extends RuntimeException {}
