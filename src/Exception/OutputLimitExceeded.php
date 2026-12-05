<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** A child pipe exceeded its byte budget. Inspect the dispatch state before retrying the command. */
final class OutputLimitExceeded extends TransportFailure {}
