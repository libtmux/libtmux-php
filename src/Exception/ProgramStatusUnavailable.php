<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The retained pane has no attributable exit code or termination signal. */
final class ProgramStatusUnavailable extends TransportFailure {}
