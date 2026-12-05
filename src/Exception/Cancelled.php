<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The caller cancelled an operation. Inspect the dispatch state before repeating an action. */
class Cancelled extends TransportFailure {}
