<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** A selection required at most one row and found several. Refine the predicate or inspect {@link \LibTmux\Query\Selection::toArray()}. */
final class MultipleMatchesException extends RuntimeException {}
