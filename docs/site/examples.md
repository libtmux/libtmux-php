# Run the PHP examples

Run these programs from `vendor/libtmux/libtmux-php` in a Composer application, or from the root of a source checkout. Each one creates and closes a private tmux server.

`examples/bootstrap.php` finds Composer's autoloader for them. In your own program, require `vendor/autoload.php`.

## Start a private server

[Open `examples/quickstart.php`](../../examples/quickstart.php)

```console
$ php examples/quickstart.php
%0
```

```php file="examples/quickstart.php"
```

## Discover a borrowed server

[Open `examples/ownership.php`](../../examples/ownership.php)

```console
$ php examples/ownership.php
explicit socket, 0 sessions
```

```php file="examples/ownership.php"
```

## Select exactly one pane

[Open `examples/select-pane.php`](../../examples/select-pane.php)

```console
$ php examples/select-pane.php
%1 is active in work
```

```php file="examples/select-pane.php"
```

## Split a pane and capture its output

[Open `examples/split-and-capture.php`](../../examples/split-and-capture.php)

```console
$ php examples/split-and-capture.php
Captured reply=ready on %1
```

```php file="examples/split-and-capture.php"
```

## Exchange a saved filter

[Open `examples/filter-exchange.php`](../../examples/filter-exchange.php)

```console
$ php examples/filter-exchange.php
{"version":1,"target":"pane","expr":{"op":"eq","field":"pane_active","value":true}}
%0
{"version":1,"model":"pane","where":{"pane_active":"1"}}
%0
```

```php file="examples/filter-exchange.php"
```

## Traverse linked windows

[Open `examples/shared-links.php`](../../examples/shared-links.php)

```console
$ php examples/shared-links.php
2 sessions contain the first pane
2 physical panes, 4 pane rows
```

```php file="examples/shared-links.php"
```

## Inspect a live query plan

`explain()` makes no tmux calls. `fetch()` captures a full snapshot.
With a native predicate and a snapshot that contains panes, `fetch()`
also verifies the candidate IDs with tmux.

[Open `examples/query-plan.php`](../../examples/query-plan.php)

```console
$ php examples/query-plan.php
#{e|>=|:#{pane_width},40}
%0
```

```php file="examples/query-plan.php"
```

## Read pane geometry

[Open `examples/layout.php`](../../examples/layout.php)

```console
$ php examples/layout.php
horizontal split with 2 panes
tiled
```

```php file="examples/layout.php"
```

## Run a batch

[Open `examples/batch.php`](../../examples/batch.php)

```console
$ php examples/batch.php
completed work
```

```php file="examples/batch.php"
```

## Recover after server replacement

[Open `examples/recover-reference.php`](../../examples/recover-reference.php)

```console
$ php examples/recover-reference.php
The endpoint changed. Selected %0 on the new server.
```

```php file="examples/recover-reference.php"
```

## Read a live pane response

Install the optional event loop from your application's root. Supported tmux client/daemon pairs are 3.7/3.7, 3.7a/3.7a, 3.8/3.8.

```console
$ composer require revolt/event-loop:^1
```

[Open `examples/watch-output.php`](../../examples/watch-output.php)

```console
$ php examples/watch-output.php
answer=42
```

```php file="examples/watch-output.php"
```

## Collect a short-lived program’s result

A retained program needs tmux 3.7 or later. An older daemon refuses the start.
One server handle has room for six open jobs. Close a job to make room for the next, also when its program has ended.

If another client copies the pane to a log with `pipe-pane`, wait for the job before you close it. Closing removes the pane, and the log loses what its command has not read.

[Open `examples/retained-program.php`](../../examples/retained-program.php)

```console
$ php examples/retained-program.php
42
```

```php file="examples/retained-program.php"
```

[Select a pane from a snapshot](getting-started.md) · [Observation fields](../fields.md)
