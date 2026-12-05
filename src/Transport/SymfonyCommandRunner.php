<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/**
 * Legacy name for the synchronous runner.
 *
 * @deprecated Use SyncCommandRunner.
 * @see SyncCommandRunner::run()
 */
final class SymfonyCommandRunner extends SyncCommandRunner {}
