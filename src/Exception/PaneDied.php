<?php

declare(strict_types=1);

namespace LibTmux\Exception;

use RuntimeException;

/** A retained pane exited before the screen contained the requested text. Read its final screen with {@link \LibTmux\PaneTarget::capture()}. */
final class PaneDied extends RuntimeException {}
