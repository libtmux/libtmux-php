# Select a pane from a snapshot

Create a private tmux server with [`Server::createPrivate()`](../api.md#libtmux-server-createprivate). Close the handle in `finally` to release the server and its socket. A borrowed connection can close independently.

```php file="examples/select-pane.php"
```

Take one [`Server::snapshot()`](../api.md#libtmux-server-snapshot) and select the session named `work`.
Follow its active window link to the window, then select that window's active pane.
[`Selection::one()`](../api.md#libtmux-query-selection-one) returns the single match and raises an exception for zero or multiple matches.
