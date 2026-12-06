#!/usr/bin/env python3
"""Verify the PHP filter wire profiles against the pinned Rust and TypeScript codecs."""

import argparse
import json
import os
import shutil
import subprocess
import sys
import tarfile
from pathlib import Path
from tempfile import TemporaryDirectory

RUST_REVISION = "4640e707a93a2a7da39bed767bad499ef284d9b0"
TS_REVISION = "032324c66bd0fb6534b9cdd450838a6ba4890188"
RUST_TOOLCHAIN = "1.99.1"
BUN_VERSION = "1.3.14"
INPUTS = Path(__file__).resolve().parent


def extract_checkout(repository, revision, destination, paths=()):
    archive = destination.with_suffix(".tar")
    subprocess.run(
        ["git", "-C", repository, "archive", "--format=tar", "-o", archive, revision, *paths],
        check=True,
    )
    destination.mkdir()
    with tarfile.open(archive) as bundle:
        bundle.extractall(destination, filter="data")


def build_rust_adapter(source, directory, offline):
    crate = directory / "adapter"
    (crate / "src").mkdir(parents=True)
    shutil.copyfile(INPUTS / "peer.rs", crate / "src/main.rs")
    shutil.copyfile(INPUTS / "Cargo.lock", crate / "Cargo.lock")
    dependency = json.dumps(str(source / "crates/libtmux-core"))
    manifest = crate / "Cargo.toml"
    manifest.write_text(
        '[package]\nname = "libtmux-php-filter-interop"\nversion = "0.0.0"\nedition = "2024"\n'
        '\n[dependencies]\nserde_json = "1"\n'
        "libtmux-core = { path = " + dependency + ', features = ["query", "serde"] }\n'
    )
    target = directory / "target"
    jobs = str(os.cpu_count() or 2)
    command = [
        "cargo",
        "+" + RUST_TOOLCHAIN,
        "build",
        "--quiet",
        "--locked",
        "-j",
        jobs,
        "--manifest-path",
        manifest,
        "--target-dir",
        target,
    ]
    if offline:
        command.append("--offline")
    subprocess.run(command, check=True)
    return target / "debug/libtmux-php-filter-interop"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--php-root", type=Path, required=True, help="PHP checkout with Composer dependencies installed"
    )
    parser.add_argument(
        "--rust-repo",
        type=Path,
        required=False,
        help="local Git checkout containing the pinned Rust revision (required unless --adapter-cache hits)",
    )
    parser.add_argument(
        "--ts-repo", type=Path, required=True, help="local Git checkout containing the pinned TS revision"
    )
    parser.add_argument(
        "--output",
        type=Path,
        required=True,
        help="short scratch directory for reports and the private socket",
    )
    parser.add_argument(
        "--adapter-cache",
        type=Path,
        required=False,
        help="optional path to a cached libtmux-php-filter-interop binary; populates on miss",
    )
    parser.add_argument("--bun", default="bun", help="Bun 1.3.14 executable")
    parser.add_argument("--offline", action="store_true", help="require cached locked Cargo dependencies")
    args = parser.parse_args()
    tmux = shutil.which(os.environ.get("LIBTMUX_TEST_TMUX", "").strip() or "tmux")
    if tmux is None:
        parser.error("Set LIBTMUX_TEST_TMUX to the tmux 3.8 executable.")
    if subprocess.check_output([tmux, "-V"], text=True).strip() != "tmux 3.8":
        parser.error("Set LIBTMUX_TEST_TMUX to the tmux 3.8 executable.")
    bun = shutil.which(args.bun)
    if bun is None or subprocess.check_output([bun, "--version"], text=True).strip() != BUN_VERSION:
        parser.error(f"--bun must select Bun {BUN_VERSION}.")

    cached_adapter = args.adapter_cache.resolve() if args.adapter_cache else None
    adapter_hit = bool(cached_adapter and cached_adapter.is_file() and os.access(cached_adapter, os.X_OK))
    if not adapter_hit and args.rust_repo is None:
        parser.error("--rust-repo is required when --adapter-cache is absent or cold.")

    output = args.output.resolve()
    output.mkdir(mode=0o700, parents=True, exist_ok=True)
    with TemporaryDirectory(dir=output, prefix="peers-") as temporary:
        directory = Path(temporary)
        ts_source = directory / "ts"
        extract_checkout(args.ts_repo, TS_REVISION, ts_source, ["packages/libtmux/src"])
        if adapter_hit:
            adapter = cached_adapter
        else:
            rust_source = directory / "rs"
            extract_checkout(args.rust_repo, RUST_REVISION, rust_source)
            adapter = build_rust_adapter(rust_source, directory, args.offline)
            if cached_adapter:
                cached_adapter.parent.mkdir(parents=True, exist_ok=True)
                tmp_adapter = cached_adapter.with_suffix(".tmp")
                shutil.copy2(adapter, tmp_adapter)
                os.chmod(tmp_adapter, 0o755)
                tmp_adapter.replace(cached_adapter)
        subprocess.run(
            [
                sys.executable,
                INPUTS / "run.py",
                args.php_root.resolve(),
                tmux,
                bun,
                ts_source / "packages/libtmux/src",
                adapter,
                output,
            ],
            check=True,
        )


if __name__ == "__main__":
    main()
