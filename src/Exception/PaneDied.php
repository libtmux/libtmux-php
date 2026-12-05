<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** The program exited before input or a screen match. Read its final screen with {@link \LibTmux\PaneTarget::capture()}. */
final class PaneDied extends RuntimeException {}
