# Verify filter interchange

`LibTmux\Query\FilterCodec` accepts a JSON string or a checked PHP array.
The default Rust V1 profile uses `version`, `target` and `expr`. For panes,
sessions, windows and clients it covers equality, list membership, the
catalogued numeric comparisons and boolean composition. Numeric operands
use decimal strings within the peer field's integer range. The explicit
TypeScript V1 profile uses `version`, `model` and `where` and supports
pane activity equality with `"0"` and `"1"`. [Rust schema](../../docs/filter-rust-v1.schema.json) · [TypeScript schema](../../docs/filter-ts-v1.schema.json)

Use local filters for graph relations, PCRE and byte substring matching.
Rust treats an empty current command as absent. Encoding an equality or
list that matches the empty string on that field raises a path-specific
exception. Documents allow up to 262,144 bytes, 512 expression nodes,
24 nested levels, 128 entries per list and 4,096 scalar operands.

## Run the peer comparison

Run the verifier on 64-bit Linux with PHP and the checkout's Composer dependencies, Python 3.12 or later, tmux 3.8, Bun 1.3.14, and rustup's Rust 1.99.1 toolchain. The fixture needs pseudoterminals, the `C.UTF-8` locale, and a `sleep` executable in `PATH`.

Set `LIBTMUX_TEST_TMUX` to the tmux 3.8 executable. Supply local Git checkouts containing Rust revision `4640e707a93a2a7da39bed767bad499ef284d9b0` and TypeScript revision `032324c66bd0fb6534b9cdd450838a6ba4890188`. The script builds from those commits in a temporary directory. Use a short output path so the owned Unix socket fits the platform's path limit.

```console
python3 scripts/interop/verify.py --php-root . --rust-repo "$LIBTMUX_RUST_REPO" --ts-repo "$LIBTMUX_TS_REPO" --output "$RUNNER_TEMP/p6"
```

Use `--bun` to select an installed Bun binary. Pass `--offline` when Cargo's locked dependencies are cached. Set `PHP_BINARY` to choose a PHP executable. A successful run writes `cases.json` and `result.json` under the supplied output directory.

The verifier exercises the PHP, Rust, and TypeScript codecs on ordered rows from one owned daemon. It checks the peer's re-encoded document and each row's boolean match in both directions. A separate malformed UTF-8 case replaces one title in memory on both sides. The native corpus includes a pane with an empty current command and two ordinary terminal clients.
