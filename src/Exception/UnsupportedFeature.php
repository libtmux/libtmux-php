<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The selected engine or daemon release cannot perform the operation. */
final class UnsupportedFeature extends TransportFailure {}
