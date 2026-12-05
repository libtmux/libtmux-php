<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The exact target pane has disappeared. Select a pane from a fresh snapshot. */
final class TargetGone extends TransportFailure {}
