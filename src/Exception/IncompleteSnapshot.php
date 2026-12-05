<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The captured rows disagree about membership. Inspect the snapshot diagnostics and request a fresh observation. */
final class IncompleteSnapshot extends RuntimeException {}
