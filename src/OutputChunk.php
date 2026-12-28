<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Model\PaneId;

/** A binary fragment from one pane on the current control attachment. */
final readonly class OutputChunk
{
    /**
     * Created by the library. Read chunks with {@link OutputSubscription::next()}.
     *
     * @param PaneId $paneId The pane that wrote the output.
     * @param string $bytes The output as raw bytes. A line can continue in the next chunk of the same pane.
     */
    public function __construct(public PaneId $paneId, public string $bytes) {}
}
