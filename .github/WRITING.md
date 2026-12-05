# Writing

Use the [libtmux writing guide][org-writing] for voice, Markdown, comments,
and commits. The [contributing guide](CONTRIBUTING.md) covers setup and
verification.

## PHP documentation

- Lead with the caller's task. Use the same nouns as tmux for servers,
  sessions, windows, and panes. Spell PHP, Composer, and tmux consistently.
- Put Composer package names, PHP symbols, file paths, and command-line flags
  in backticks. Use fully qualified class names or show the `use` imports
  an example requires.
- Describe observable results, exceptions, and ownership when they affect a
  caller. Put each runnable shell command in its own `console` fence and PHP
  examples in `php` fences.
- Document capabilities after they are verified in the PHP port. State the
  versions exercised when a result depends on PHP or tmux.
- Keep comments for protocol details, ordering constraints, and failure
  modes that a reader could otherwise miss.

## Port and package READMEs

- Open with the port artwork and a badge row. Link CI and the declared
  license. Add a registry version and libtmux.org badge when those pages
  serve the published package.
- Use tasks for section headings and keep paragraphs to three lines. For a
  public API example, link the symbol in the heading to its reference and
  say what a caller can do with it.
- Copy examples from files CI executes. Start PHP excerpts with their
  imports. Each example creates a private server through the library and
  closes it in `finally`. Show its output, at most one note, and a guide link.
- Show queries, planning, batching, and control mode as each ships. Give
  requirements as usable floors. Keep toolchain patch versions and runner
  details in the contributing guide.
- Link each published package to its source, API reference, and registry.
  Close with short bullets covering limits and support. [Shared README shape][readme-shape]

## Commits and reviews

Use the organization's scoped subject and imperative verb. Keep each commit
to one change. Give the reason under `why:` and list the concrete changes
under `what:`. Write pull requests for a reviewer who has only the diff and
the description. [Commit and pull request conventions][org-commits]

[org-writing]: https://github.com/libtmux/.github/blob/main/WRITING.md
[org-commits]: https://github.com/libtmux/.github/blob/main/WRITING.md#commits-and-pull-requests
[readme-shape]: https://github.com/libtmux/central/blob/aa06634f3781f858c63249a5227543e62e40679e/docs/decisions/0005-readme-shape.md
