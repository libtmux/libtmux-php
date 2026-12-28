# Select a pane from a snapshot

This program selects the active pane of the session named `work`. Composer installs it with the package, so you can run it from your application:

```console
$ php vendor/libtmux/libtmux-php/examples/select-pane.php
%1 is active in work
```

```php file="examples/select-pane.php"
```

`bootstrap.php` loads your application's autoloader for the programs in `examples/`. In your own program, require `vendor/autoload.php`.

[`Server::createPrivate()`](../api.md#libtmux-server-createprivate) starts a tmux server that belongs to the program. Close the handle in `finally` to stop the server and remove its socket.

One [`Server::snapshot()`](../api.md#libtmux-server-snapshot) reads every session, window and pane at once. The program selects the session named `work`, follows its active window link to the window, and selects that window's active pane.
[`Selection::one()`](../api.md#libtmux-query-selection-one) returns the single match. It throws for no match and for more than one.
