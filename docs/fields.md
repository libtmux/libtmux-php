# Observation fields

Use the generated field methods with `Selection::matching()`. Each method is local to its observation model.

## Pane

| Field | tmux token | Value | Available from | Operations |
|---|---|---|---|---|
| `id()` | `pane_id` | pane-id | 3.3a | eq, in |
| `windowId()` | `window_id` | window-id | 3.3a | eq, in |
| `width()` | `pane_width` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `height()` | `pane_height` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `active()` | `pane_active` | bool | 3.3a | eq, in |
| `title()` | `pane_title` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `currentCommand()` | `pane_current_command` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `dead()` | `pane_dead` | bool | 3.3a | eq, in |
| `exitStatus()` | `pane_dead_status` | nullable-uint | 3.3a | eq, in, gt, gte, lt, lte, is_null |
| `left()` | `pane_left` | int | 3.3a | eq, in, gt, gte, lt, lte |
| `top()` | `pane_top` | int | 3.3a | eq, in, gt, gte, lt, lte |
| `floating()` | `pane_floating_flag` | bool | 3.8 | eq, in |
| `modal()` | `pane_modal_flag` | bool | 3.8 | eq, in |
| `z()` | `pane_z` | nullable-uint | 3.8 | eq, in, gt, gte, lt, lte, is_null |
| `placementKind()` | derived | placement | 3.3a | eq, in |
| `window()` | local relation | Window | 3.3a | is, isNot |

## Window

| Field | tmux token | Value | Available from | Operations |
|---|---|---|---|---|
| `id()` | `window_id` | window-id | 3.3a | eq, in |
| `name()` | `window_name` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `width()` | `window_width` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `height()` | `window_height` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `paneCount()` | `window_panes` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `rawLayout()` | `window_layout` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `rawVisibleLayout()` | `window_visible_layout` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `zoomed()` | `window_zoomed_flag` | bool | 3.3a | eq, in |
| `panes()` | local relation | Pane | 3.3a | any, all, none |

## WindowLink

| Field | tmux token | Value | Available from | Operations |
|---|---|---|---|---|
| `windowId()` | `window_id` | window-id | 3.3a | eq, in |
| `sessionId()` | `session_id` | session-id | 3.3a | eq, in |
| `index()` | `window_index` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `active()` | `window_active` | bool | 3.3a | eq, in |
| `window()` | local relation | Window | 3.3a | is, isNot |
| `session()` | local relation | Session | 3.3a | is, isNot |

## Session

| Field | tmux token | Value | Available from | Operations |
|---|---|---|---|---|
| `id()` | `session_id` | session-id | 3.3a | eq, in |
| `name()` | `session_name` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `linkCount()` | `session_windows` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `windowLinks()` | local relation | WindowLink | 3.3a | any, all, none |

## Client

| Field | tmux token | Value | Available from | Operations |
|---|---|---|---|---|
| `name()` | `client_name` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `tty()` | `client_tty` | text | 3.3a | eq, in, contains, starts_with, ends_with, pcre |
| `pid()` | `client_pid` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `created()` | `client_created` | uint | 3.3a | eq, in, gt, gte, lt, lte |
| `sessionId()` | `session_id` | nullable-session-id | 3.3a | eq, in, is_null |
| `session()` | local relation | Session | 3.3a | is, isNot |
