<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The query requires native evaluation that its plan cannot provide. Inspect {@link \LibTmux\Query\PaneQuery::explain()}. */
final class UnsupportedPushdown extends RuntimeException {}
