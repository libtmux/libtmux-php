# Observation fields

Choose a field on the model you select. The native projection column gives the tmux format read by a snapshot. PHP computes derived values and relations. Each row lists the methods available locally and those accepted by each saved-filter profile.

Apply a local predicate with [`Selection::matching()`](api.md#libtmux-query-selection-matching). Text fields support `startsWith()` and `matches(PcrePattern)` locally. Saving either predicate in either profile throws [`UnrepresentableFilter`](api.md#libtmux-exception-unrepresentablefilter). For supported integer fields, Rust V1 encodes `between(2, 4)` as an inclusive `gte` and `lte` joined with `and`.

Save `PaneFields::active()->eq(true)` to exchange pane activity in either profile. Pass the same profile to [`FilterCodec::encode()`](api.md#libtmux-query-filtercodec-encode) and [`FilterCodec::decode()`](api.md#libtmux-query-filtercodec-decode). The [filter exchange example](../examples/filter-exchange.php) reloads both documents and selects the active pane on a private server.

Validate a saved filter with its [Rust V1 schema](filter-rust-v1.schema.json) or [TypeScript V1 schema](filter-ts-v1.schema.json).

## Pane

| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |
|---|---|---|---|---|---|---|
| <a id="field-pane-id"></a>[`id()`](api.md#libtmux-query-panefields-id) | `pane_id` | pane-id | 3.3a | `eq()`, `in()` | `eq()`, `in()` | — |
| <a id="field-pane-windowid"></a>[`windowId()`](api.md#libtmux-query-panefields-windowid) | `window_id` | window-id | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-pane-width"></a>[`width()`](api.md#libtmux-query-panefields-width) | `pane_width` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-pane-height"></a>[`height()`](api.md#libtmux-query-panefields-height) | `pane_height` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-pane-active"></a>[`active()`](api.md#libtmux-query-panefields-active) | `pane_active` | bool | 3.3a | `eq()`, `in()` | `eq()`, `in()` | `eq()` |
| <a id="field-pane-title"></a>[`title()`](api.md#libtmux-query-panefields-title) | `pane_title` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-pane-currentcommand"></a>[`currentCommand()`](api.md#libtmux-query-panefields-currentcommand) | `pane_current_command` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-pane-dead"></a>[`dead()`](api.md#libtmux-query-panefields-dead) | `pane_dead` | bool | 3.3a | `eq()`, `in()` | `eq()`, `in()` | — |
| <a id="field-pane-exitstatus"></a>[`exitStatus()`](api.md#libtmux-query-panefields-exitstatus) | `pane_dead_status` | nullable-uint | 3.3a | `isNull()`, `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — | — |
| <a id="field-pane-left"></a>[`left()`](api.md#libtmux-query-panefields-left) | `pane_left` | int | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-pane-top"></a>[`top()`](api.md#libtmux-query-panefields-top) | `pane_top` | int | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-pane-floating"></a>[`floating()`](api.md#libtmux-query-panefields-floating) | `pane_floating_flag` | bool | 3.8 | `eq()`, `in()` | — | — |
| <a id="field-pane-modal"></a>[`modal()`](api.md#libtmux-query-panefields-modal) | `pane_modal_flag` | bool | 3.8 | `eq()`, `in()` | — | — |
| <a id="field-pane-z"></a>[`z()`](api.md#libtmux-query-panefields-z) | `pane_z` | nullable-uint | 3.8 | `isNull()`, `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — | — |
| <a id="field-pane-placementkind"></a>[`placementKind()`](api.md#libtmux-query-panefields-placementkind) | derived | placement | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-pane-window"></a>[`window()`](api.md#libtmux-query-panefields-window) | local relation | Window | 3.3a | `is()`, `isNot()` | — | — |

## Window

| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |
|---|---|---|---|---|---|---|
| <a id="field-window-id"></a>[`id()`](api.md#libtmux-query-windowfields-id) | `window_id` | window-id | 3.3a | `eq()`, `in()` | `eq()`, `in()` | — |
| <a id="field-window-name"></a>[`name()`](api.md#libtmux-query-windowfields-name) | `window_name` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-window-width"></a>[`width()`](api.md#libtmux-query-windowfields-width) | `window_width` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-window-height"></a>[`height()`](api.md#libtmux-query-windowfields-height) | `window_height` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-window-panecount"></a>[`paneCount()`](api.md#libtmux-query-windowfields-panecount) | `window_panes` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-window-rawlayout"></a>[`rawLayout()`](api.md#libtmux-query-windowfields-rawlayout) | `window_layout` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | — | — |
| <a id="field-window-rawvisiblelayout"></a>[`rawVisibleLayout()`](api.md#libtmux-query-windowfields-rawvisiblelayout) | `window_visible_layout` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | — | — |
| <a id="field-window-zoomed"></a>[`zoomed()`](api.md#libtmux-query-windowfields-zoomed) | `window_zoomed_flag` | bool | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-window-panes"></a>[`panes()`](api.md#libtmux-query-windowfields-panes) | local relation | Pane | 3.3a | `any()`, `all()`, `none()` | — | — |

## WindowLink

| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |
|---|---|---|---|---|---|---|
| <a id="field-windowlink-windowid"></a>[`windowId()`](api.md#libtmux-query-windowlinkfields-windowid) | `window_id` | window-id | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-windowlink-sessionid"></a>[`sessionId()`](api.md#libtmux-query-windowlinkfields-sessionid) | `session_id` | session-id | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-windowlink-index"></a>[`index()`](api.md#libtmux-query-windowlinkfields-index) | `window_index` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — | — |
| <a id="field-windowlink-active"></a>[`active()`](api.md#libtmux-query-windowlinkfields-active) | `window_active` | bool | 3.3a | `eq()`, `in()` | — | — |
| <a id="field-windowlink-window"></a>[`window()`](api.md#libtmux-query-windowlinkfields-window) | local relation | Window | 3.3a | `is()`, `isNot()` | — | — |
| <a id="field-windowlink-session"></a>[`session()`](api.md#libtmux-query-windowlinkfields-session) | local relation | Session | 3.3a | `is()`, `isNot()` | — | — |

## Session

| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |
|---|---|---|---|---|---|---|
| <a id="field-session-id"></a>[`id()`](api.md#libtmux-query-sessionfields-id) | `session_id` | session-id | 3.3a | `eq()`, `in()` | `eq()`, `in()` | — |
| <a id="field-session-name"></a>[`name()`](api.md#libtmux-query-sessionfields-name) | `session_name` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-session-linkcount"></a>[`linkCount()`](api.md#libtmux-query-sessionfields-linkcount) | `session_windows` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-session-windowlinks"></a>[`windowLinks()`](api.md#libtmux-query-sessionfields-windowlinks) | local relation | WindowLink | 3.3a | `any()`, `all()`, `none()` | — | — |

## Client

| PHP field | Native projection | Value | tmux floor | Local PHP methods | Rust V1 | TypeScript V1 |
|---|---|---|---|---|---|---|
| <a id="field-client-name"></a>[`name()`](api.md#libtmux-query-clientfields-name) | `client_name` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-client-tty"></a>[`tty()`](api.md#libtmux-query-clientfields-tty) | `client_tty` | text | 3.3a | `eq()`, `in()`, `contains()`, `startsWith()`, `endsWith()`, `matches()` | `eq()`, `in()` | — |
| <a id="field-client-pid"></a>[`pid()`](api.md#libtmux-query-clientfields-pid) | `client_pid` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — |
| <a id="field-client-created"></a>[`created()`](api.md#libtmux-query-clientfields-created) | `client_created` | uint | 3.3a | `eq()`, `in()`, `gt()`, `gte()`, `lt()`, `lte()`, `between()` | — | — |
| <a id="field-client-sessionid"></a>[`sessionId()`](api.md#libtmux-query-clientfields-sessionid) | `session_id` | nullable-session-id | 3.3a | `isNull()`, `eq()`, `in()` | — | — |
| <a id="field-client-session"></a>[`session()`](api.md#libtmux-query-clientfields-session) | local relation | Session | 3.3a | `is()`, `isNot()` | — | — |
