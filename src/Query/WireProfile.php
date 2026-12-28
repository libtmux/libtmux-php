<?php

declare(strict_types=1);

namespace LibTmux\Query;

/** The JSON format of a saved filter: the one for libtmux in Rust, or the one for TypeScript. */
enum WireProfile: string
{
    /** Version 1 of the Rust format. It cannot hold relations, null tests, patterns or matches on part of a text. */
    case RustV1 = 'rust-v1';
    /** Version 1 of the TypeScript format. It can hold only an `eq()` on {@link PaneFields::active()}. */
    case TypeScriptV1 = 'ts-v1';
}
