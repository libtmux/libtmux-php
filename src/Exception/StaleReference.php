<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The observed daemon has been replaced. Select and bind a new target before issuing another action. */
final class StaleReference extends TransportFailure {}
