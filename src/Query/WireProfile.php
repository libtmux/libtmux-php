<?php

declare(strict_types=1);

namespace LibTmux\Query;

/** The JSON format of a saved filter: the one for libtmux in Rust, or the one for TypeScript. */
enum WireProfile: string
{
    case RustV1 = 'rust-v1';
    case TypeScriptV1 = 'ts-v1';
}
