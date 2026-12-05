<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use InvalidArgumentException;

/** The chosen saved-filter profile cannot express this predicate or operand. Use a supported filter or evaluate it in PHP. */
final class UnrepresentableFilter extends InvalidArgumentException {}
