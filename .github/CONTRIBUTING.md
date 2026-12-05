# Contributing

## Set up PHP

[.tool-versions](../.tool-versions) pins the development interpreter.
Install the build prerequisites for your platform, then install PHP with
mise. Its PHP plugin also installs Composer. [PHP plugin setup][vfox]

```console
$ mise install
```

Check which interpreter Composer uses.

```console
$ mise exec -- composer --version
```

## Review a change

Check whitespace before submitting a change.

```console
$ git diff --check
```

## Changes involving tmux

Use a unique socket in a private temporary directory for each test. Clear
inherited tmux selectors and clean up the server the test started.

## Pull requests

Keep one subject per change. Describe what a contributor or caller can
observe and list the checks you ran. Follow the [writing guide](WRITING.md)
for commit messages. Send port changes to the private organization
repository on `origin`. The personal remote is independent and stays empty.

[vfox]: https://github.com/jdx/vfox-php#readme
