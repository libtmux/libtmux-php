# Contributing

The PHP port runs on 64-bit Linux. Its synchronous core requires PHP 8.4
or newer in the 8.x line, Composer 2 and tmux 3.3a or newer.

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

## Check the package

From the repository root, install the contributor lockfile.

```console
$ mise exec -- composer install
```

Validate the manifest and lockfile.

```console
$ mise exec -- composer validate --strict
```

Check that the current PHP installation satisfies the locked requirements.

```console
$ mise exec -- composer check-platform-reqs --lock
```

Review whitespace and resolve relative links after moving a guide or image.

```console
$ git diff --check
```

Use the following Composer scripts. PHPStan checks supported syntax and
types at level max with `phpVersion: 80400`. The lockfile includes PHPUnit
13 and the PHP-CS-Fixer shim with the `@PER-CS3x0` rules.

| Command | Checks |
|---|---|
| `composer lint` | Parse each PHP source, test, example and tooling file. |
| `composer test` | Run the unit suite. |
| `composer test:integration` | Exercise the selected tmux binary on private endpoints. |
| `composer analyse` | Check sources, tests and complete example programs. |
| `composer analyse:consumer` | Verify the reported error for a filter of the wrong model. |
| `composer format:check` | Check formatting on PHP 8.5. |
| `composer examples` | Run the documented programs and verify their output and README excerpts. |
| `composer generated:check` | Compare field, schema, capability and PHP reference files with their generators. |
| `composer check` | Run the full development gate on PHP 8.5 with a supported tmux. |
| `composer test:consumer` | Package the current Git commit and install it in a separate application using `--no-dev`. |

For example, run the full gate from the repository root with a real PHP
8.5 interpreter and an explicitly selected release of tmux.

```console
$ LIBTMUX_TEST_TMUX=/opt/tmux/3.8/bin/tmux mise exec php@8.5 -- composer check
```

## Package and CI conventions

The package is a Composer `library`. Declare PHP and required extensions in
`require`. Put contributor tools in `require-dev`. Let Git tags supply release
versions. Symfony Process and Laravel Prompts use this layout for their CLI
libraries. [Composer libraries][composer] · [Symfony Process][process] ·
[Laravel Prompts][prompts]

CI installs Composer 2.11.4 on Ubuntu 24.04 and runs PHP 8.4, 8.5 and 8.6
against tmux 3.3a and 3.8. PHP 8.5 also exercises 3.3 refusal and the
3.4, 3.6b, 3.7 and 3.7a capability boundaries. Symfony's matrix exercises these PHP branches.
Laravel Prompts uses a read-only token, pins actions by commit, and disables
coverage for jobs that do not measure it. The PHP port uses those conventions
for contributor checks. [Symfony workflow][symfony-ci] · [Prompts workflow][prompts-ci]

The floor job builds PHP 8.4.0 from its upstream tag and installs the
private library in a no-dev application. The quality job also checks an
application that requires Symfony Process itself. The contributor lock
targets PHP 8.4.1 because its development tools require that patch.

## Changes involving tmux

When adding live tests, compatibility checks, or runnable examples, read a
nonblank `LIBTMUX_TEST_TMUX` as the executable under test. Otherwise resolve
`tmux` on `PATH`. Keep this variable local to the harness.

Clear `TMUX`, `TMUX_PANE`, `LIBTMUX_SOCKET`, `LIBTMUX_SOCKET_PATH`, and
`LIBTMUX_SOCKET_NAME` for the code under test and its children. A discovery
test sets its own selectors. Pass `-S` with a unique socket path inside a
fresh directory with mode `0700`.

For a test of default or named (`-L`) sockets, set `TMUX_TMPDIR` and
`LIBTMUX_TEST_SANDBOX` to the same private directory. Verify both are
nonempty and equal before starting or stopping the server. Reap the server
the test owns and remove its directory. An external arena owns its server
and cleanup. [Test harness environment][harness]

### Qualify runtime support

The core floor is tmux 3.3a. Qualify ordinary operations against
the connected daemon and check the selected executable before starting a
new server. Keep patch letters in comparisons. Cover raw commands, batches,
replacement servers, and below-floor refusal before effects. [Core support][core]

Qualify optional operations on the releases where they work, fall back, or
refuse. Record the PHP, client and daemon versions, port revision, engine,
workload, and observable outcome. Generate the root `capabilities.json`
from the guards with `php scripts/generate-capabilities.php`. The full gate
checks its drift and API links. [Optional features][optional] · [Capability claims][claims]

Run `php scripts/benchmark.php` separately to compare individually issued
commands with the same batched workload. It reports elapsed time, tmux
client calls, replies, ordered selections, linked rows and teardown.
Qualification instructions for the peer profiles live with their
scripts. [Peer qualification](../scripts/interop/README.md)

### Update the API reference

`docs/api.md` and `docs/site/examples.md` are generated from the PHPDoc in
`src/` and the programs in `examples/`. After editing either, run
`php scripts/site/export.php --write` and commit the result.
`composer docs:api` checks both files for drift.

### Publish the documentation

Each push to master publishes the guides, examples and reference at
[libtmux.org/php](https://libtmux.org/php/). libtmux/docs builds them, at the
commit that [`docs.yml`](workflows/docs.yml) pins. A pull request builds the
same pages without publishing, so a broken guide link or export fails there.

It also fails when a new public name has no version. End the PHPDoc text of the
new type or member with a paragraph such as `versionadded: 1.2.0`, naming the
release that will add it.

## Pull requests

Keep one subject per change. Describe what a contributor or caller can
observe and list the checks you ran. Follow the [writing guide](WRITING.md)
for commit messages. Send port changes to the organization
repository on `origin`. The personal remote is independent and stays empty.

[vfox]: https://github.com/jdx/vfox-php#readme
[composer]: https://getcomposer.org/doc/02-libraries.md
[process]: https://github.com/symfony/process/blob/6090a3886813c9ec1c315ba74e78d6229198bc7b/composer.json
[prompts]: https://github.com/laravel/prompts/blob/3e8b0249c94f5eecd8970976a59ab021868b9335/composer.json
[symfony-ci]: https://github.com/symfony/symfony/blob/253d8abaf9134ebd700cd43fa076db50fcdf17df/.github/workflows/unit-tests.yml
[prompts-ci]: https://github.com/laravel/prompts/blob/3e8b0249c94f5eecd8970976a59ab021868b9335/.github/workflows/tests.yml
[core]: https://github.com/libtmux/central/blob/aa06634f3781f858c63249a5227543e62e40679e/docs/decisions/0001-core-tmux-support.md
[optional]: https://github.com/libtmux/central/blob/aa06634f3781f858c63249a5227543e62e40679e/docs/decisions/0002-optional-tmux-features.md
[claims]: https://github.com/libtmux/central/blob/aa06634f3781f858c63249a5227543e62e40679e/docs/decisions/0003-capability-claims.md
[harness]: https://github.com/libtmux/central/blob/aa06634f3781f858c63249a5227543e62e40679e/docs/decisions/0006-test-harness-environment.md
