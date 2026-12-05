<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** A selection required one row and found none. Use {@link \LibTmux\Query\Selection::oneOrNull()} when an empty result is expected. */
final class NoMatchException extends RuntimeException {}
