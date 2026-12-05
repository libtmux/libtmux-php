<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The selected endpoint cannot be used. Check its executable, socket and whether the handle is still open. */
final class EndpointUnavailable extends TransportFailure {}
