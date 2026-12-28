---
port: php
route: core
title: tmux client library for PHP
description: tmux client library for PHP. Control tmux, connect to and create servers, navigate sessions, windows, and panes, send keys, watch for changes via control mode, capture pane contents
cards:
  - label: Getting started
    href: ../guides/getting-started/
    body: Install the package with Composer and start a private server.
  - label: Select a pane
    href: ../guides/select-a-pane/
    body: Follow a session's active window to its active pane.
  - label: Examples
    href: ../examples/
    body: Run complete programs and compare each with its expected output.
  - label: Observation fields
    href: ../topics/observation-fields/
    body: Find the tmux format behind each field and the filters it accepts.
  - label: API reference
    href: ../reference/
    body: Read the classes, methods and properties with their PHPDoc.
---

[`Server::snapshot()`](../reference/libtmux-server-snapshot/) reads the
sessions, windows, panes and clients of a server into one object. Filtering
it runs no tmux command, so the values stay as they were when tmux reported
them.

To act on a pane, pass its `ref` to
[`Server::pane()`](../reference/libtmux-server-pane/). A `ref` from another
server throws
[`WrongOrigin`](../reference/libtmux-exception-wrongorigin/). The target it
returns can [send keys](../reference/libtmux-panetarget-sendkeys/),
[split](../reference/libtmux-panetarget-splithorizontal/) and
[capture](../reference/libtmux-panetarget-capture/).

[`Server::watchOutput()`](../reference/libtmux-server-watchoutput/) follows
the output of a session's panes. Install `revolt/event-loop` and connect with
a [`RevoltRunner`](../reference/libtmux-transport-revoltrunner/). The tmux
client and server must be the same release: 3.7, 3.7a or 3.8.

The library covers part of tmux. It cannot create a window on its own, split a
pane into rows, or rename, select, resize or close a session, window or pane.
[`Server::raw()`](../reference/libtmux-server-raw/) runs a few more commands,
such as `break-pane`, and its reference lists them all.
