<?php

declare(strict_types=1);

namespace LibTmux\Exception;

/** The daemon or its verified socket changed. Take a fresh snapshot and select the intended target again. */
final class StaleReference extends TransportFailure {}
