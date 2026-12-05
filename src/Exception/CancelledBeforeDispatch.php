<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** Cancellation stopped the operation before its command was sent. */
final class CancelledBeforeDispatch extends Cancelled {}
