# Agent instructions

This repository contains the PHP client library for tmux. Composer installs
the runtime, executable examples and API reference.

## Making changes

- Check the branch, remotes, and working tree before editing. Preserve
  unrelated work and symlinks. Use `rg` to find existing conventions.
- Keep each change focused. Reuse existing files and helpers. Introduce a
  public API when a caller needs it and the requested work includes it.
- Use native PHP and Composer conventions. Sibling ports inform the design.
  Verify PHP behavior in this repository before documenting it.
- Run checks through the same entry points contributors use. For a regression,
  reproduce the failure and verify the fix. Report which checks ran.
- Push authorized changes to `origin` at `libtmux/libtmux-php`. Keep the
  repository private. The independent `tony` remote is for fetching only.

## Contributor guides

- For local setup, checks, and pull requests, read the
  [contributing guide](.github/CONTRIBUTING.md).
- For PHP examples, comments, and commit messages, read the
  [writing guide](.github/WRITING.md).

`CLAUDE.md` is a relative symlink to this file. Edit shared instructions here.
