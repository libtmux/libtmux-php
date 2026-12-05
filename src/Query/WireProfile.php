<?php

declare(strict_types=1);

namespace LibTmux\Query;

enum WireProfile: string
{
    case RustV1 = 'rust-v1';
    case TypeScriptV1 = 'ts-v1';
}
