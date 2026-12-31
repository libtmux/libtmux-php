<!-- libtmux-logo -->
<p align="center">
  <picture>
    <source srcset="assets/logo.svg" type="image/svg+xml">
    <img src="assets/logo-512.png" width="128" height="128" alt="libtmux for PHP">
  </picture>
</p>
<!-- /libtmux-logo -->

<h1 align="center">libtmux for PHP</h1>

<p align="center">
  <a href="https://github.com/libtmux/libtmux-php/actions/workflows/core.yml"><img src="https://github.com/libtmux/libtmux-php/actions/workflows/core.yml/badge.svg?branch=master" alt="PHP package checks"></a>
  <a href="https://libtmux.org/php/"><img src="https://img.shields.io/badge/docs-libtmux.org-0b7285" alt="libtmux.org"></a>
  <a href="https://packagist.org/packages/libtmux/libtmux-php"><img src="https://img.shields.io/packagist/v/libtmux/libtmux-php?include_prereleases" alt="Packagist version"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-blue" alt="MIT License"></a>
</p>

Find a tmux pane, send it input and read its screen from PHP. Requires
64-bit Linux, PHP 8.4–8.x and a tmux release from 3.3a on. Development
builds and release candidates of tmux are refused.

## [Start a private server](docs/api.md#libtmux-server-createprivate)

Install the 0.0.1 alpha from Packagist in your Composer application.

```console
$ composer require 'libtmux/libtmux-php:^0.0.1@alpha'
```

Save this as `quickstart.php` in the application root and run
`php quickstart.php`. It prints the ID of the new session's first pane.
[Executable example](examples/quickstart.php)

<!-- example quickstart.php -->
```php
<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/vendor/autoload.php';

$server = Server::createPrivate();
try {
    $session = $server->newSession('work', Program::argv('cat', '-u'));
    echo $session->pane->id->value, PHP_EOL;
} finally {
    $server->close();
}
```

```text
%0
```
<!-- end example -->

## [Select the active pane in a session](docs/api.md#libtmux-query-selection-one)

A snapshot freezes pane values and relationships. You can filter its rows
repeatedly after the server closes.
[Executable example](examples/select-pane.php)

<!-- example select-pane.php -->
```php
<?php

declare(strict_types=1);

use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\Model\WindowLink;
use LibTmux\Server;
use LibTmux\Transport\Program;

require __DIR__ . '/vendor/autoload.php';

$server = Server::createPrivate();
try {
    $program = Program::argv('cat', '-u');
    $server->newSession('other', $program);
    $server->newSession('work', $program);

    $snapshot = $server->snapshot();
    $session = $snapshot->sessions()
        ->filter(static fn(Session $session): bool => $session->name === 'work')
        ->one();
    $link = $session->windowLinks()
        ->filter(static fn(WindowLink $link): bool => $link->active)
        ->one();
    $pane = $link->window()->panes()
        ->filter(static fn(Pane $pane): bool => $pane->active)
        ->one();
    echo $pane->id->value, " is active in $session->name\n";
} finally {
    $server->close();
}
```

```text
%1 is active in work
```
<!-- end example -->

Use [`oneOrNull()`](docs/api.md#libtmux-query-selection-oneornull) when a pane
may be absent. If several panes match,
[inspect the candidates](docs/api.md#libtmux-query-selection-toarray) or
[refine the filter](docs/api.md#libtmux-query-selection-matching).

## [Split and capture a pane](docs/api.md#libtmux-panetarget-splithorizontal)

Split an observed pane and wait for the program in the new pane to reply.
[Executable example](examples/split-and-capture.php)

<!-- example split-and-capture.php -->
```php
<?php

declare(strict_types=1);

use LibTmux\Server;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\Key;
use LibTmux\Transport\Program;

require __DIR__ . '/vendor/autoload.php';

$server = Server::createPrivate();
try {
    $server->newSession('work', Program::argv('cat', '-u'));
    $observed = $server->snapshot()->panes()->one();
    $code = <<<'PHP'
        $line = fgets(STDIN);
        echo "reply=", $line;
        fgets(STDIN);
        PHP;
    $worker = Program::argv(PHP_BINARY, '-r', $code);
    $right = $server->pane($observed->ref)->splitHorizontal($worker);
    $right->sendText('ready');
    $right->sendKeys(Key::Enter);
    $right->waitForText('reply=ready', Deadline::afterSeconds(2));
    echo "Captured reply=ready on $right->id\n";
} finally {
    $server->close();
}
```

```text
Captured reply=ready on %1
```
<!-- end example -->

## [Read pane output on an event loop](docs/api.md#libtmux-server-watchoutput)

Pass a `LibTmux\Transport\RevoltRunner` to the server to watch the panes in one
observed session. Install the optional driver in the application.
[Run the live example](examples/watch-output.php)

```console
$ composer require revolt/event-loop:^1
```

Use matching tmux 3.7, 3.7a or 3.8 clients and daemons for live output.
Ordinary commands work from tmux 3.3a, and retained jobs from tmux 3.7.
[Qualified operations](capabilities.json)

For queue sizes and redraw conditions, see the subscription reference.
[Subscription limits](docs/api.md#libtmux-outputsubscription) ·
[Loss reasons](docs/api.md#libtmux-exception-outputlost-property-reason)

## Work with a running server

`Server::connect()` opens the tmux server you already use. This program prints
the name of each session. Closing the handle leaves the server running.

```php
<?php

declare(strict_types=1);

use LibTmux\Server;

require __DIR__ . '/vendor/autoload.php';

$server = Server::connect();
try {
    foreach ($server->snapshot()->sessions() as $session) {
        echo $session->name, PHP_EOL;
    }
} finally {
    $server->close();
}
```

When no server is running, `snapshot()` throws `EndpointUnavailable`. To open
another server, give its socket name or path to `connect()`.
[Connection arguments](docs/api.md#libtmux-server-connect)

## Do more with a server

- Collect a short-lived program’s final screen and exit status on tmux 3.7
  or later. [Retain a program](examples/retained-program.php)
- Open a borrowed handle with an explicit socket and inspect how it was
  selected. [Discovery and ownership](examples/ownership.php)
- Save a typed filter and apply it to another snapshot.
  [Filter exchange](examples/filter-exchange.php)
- Link observed windows and select sessions by their panes.
  [Link an observed window](docs/api.md#libtmux-server-linkobservedwindow) ·
  [Shared windows and nested filters](examples/shared-links.php)
- Inspect split geometry and placement. [Read a layout](examples/layout.php)
- Inspect a live query plan and verify its pane candidates with tmux.
  [Query planning](examples/query-plan.php)
- Execute a preflighted batch and read its per-command replies.
  [Batch receipts](examples/batch.php)
- Refresh a selection after the daemon at an endpoint changes.
  [Recover a reference](examples/recover-reference.php)

On PHP 8.5, run `composer install` and `composer check` in the checkout.
[Contributor guide][contributing]

- Consult the [PHP API](docs/api.md), [field catalogue](docs/fields.md) and
  [capability manifest](capabilities.json) for available operations.
- Closing an owned handle stops its daemon. A borrowed handle leaves its daemon
  running. On a borrowed socket that cannot be pinned, snapshots support
  inspection and exact actions raise `UnverifiableTarget`.
- A live subscription returns pane bytes on qualified client and daemon pairs.
  tmux can skip output without a notification. Refresh the screen with
  `capture()` when you need the displayed state.
- For the `watchOutput()` migration and retained-job behavior, read the
  [changelog](CHANGELOG.md).
- The PHP port uses the [MIT License](LICENSE). The libtmux artwork and shared
  documentation renderer retain their upstream terms. [Artwork sources][artwork]

[contributing]: https://github.com/libtmux/libtmux-php/blob/master/.github/CONTRIBUTING.md
[artwork]: https://github.com/libtmux/libtmux-php/blob/master/assets/source.json
