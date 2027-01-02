# PHP API reference

Use [observation fields](fields.md) to build a typed filter. Declarations link to their defining source, including methods supplied by traits.

- [Start a private server](#libtmux-server-createprivate)
- [Connect to an existing server](#libtmux-server-connect)
- [Select one result](#libtmux-query-selection-one)
- [Capture a pane](#libtmux-panetarget-capture)
- [Save a filter](#libtmux-query-filtercodec-encode)
- [Read batch receipts](#libtmux-server-batch)
- [Watch pane output](#libtmux-server-watchoutput)
- [Retain a program result](#libtmux-server-startprogram)

<a id="libtmux-batchitem"></a>

### `LibTmux\BatchItem`

```php
final readonly class BatchItem
```

What happened to one command given to [`Server::batch()`](#libtmux-server-batch): its state, with a result or an error.

[Source](../src/BatchItem.php#L11)

<a id="libtmux-batchitem-property-error"></a>

### `LibTmux\BatchItem::$error`

```php
public ?Throwable $error = null
```

Why the command did not complete. Null for a completed command, and for the commands that were skipped after the batch stopped.

[Declaring type](#libtmux-batchitem) · [Source](../src/BatchItem.php#L24)

<a id="libtmux-batchitem-property-result"></a>

### `LibTmux\BatchItem::$result`

```php
public ?CommandResult $result = null
```

The reply of a completed command. Null for every other state.

[Declaring type](#libtmux-batchitem) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/BatchItem.php#L23)

<a id="libtmux-batchitem-property-state"></a>

### `LibTmux\BatchItem::$state`

```php
public BatchState $state
```

How far the command got.

[Declaring type](#libtmux-batchitem) · [`LibTmux\BatchState`](#libtmux-batchstate) · [Source](../src/BatchItem.php#L22)

<a id="libtmux-batchitem-construct"></a>

### `LibTmux\BatchItem::__construct`

```php
public function __construct(
        public BatchState $state,
        public ?CommandResult $result = null,
        public ?Throwable $error = null,
    )
```

Created by [`Server::batch()`](#libtmux-server-batch).

```php
/**
 * @param BatchState $state How far the command got.
 * @param ?CommandResult $result The reply of a completed command. Null for every other state.
 * @param ?Throwable $error Why the command did not complete. Null for a completed command, and for the commands
 *     that were skipped after the batch stopped.
 */
```

[Declaring type](#libtmux-batchitem) · [`LibTmux\BatchState`](#libtmux-batchstate) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/BatchItem.php#L21)

<a id="libtmux-batchstate"></a>

### `LibTmux\BatchState`

```php
enum BatchState: string
```

How far one command of a batch got. An `Unknown` command may have run, so inspect tmux before repeating it.

[Source](../src/BatchState.php#L8)

<a id="libtmux-batchstate-completed"></a>

### `LibTmux\BatchState::Completed`

```php
case Completed = 'completed'
```

The command succeeded. The item holds its result.

[Declaring type](#libtmux-batchstate) · [Source](../src/BatchState.php#L11)

<a id="libtmux-batchstate-failed"></a>

### `LibTmux\BatchState::Failed`

```php
case Failed = 'failed'
```

tmux reported an error, or the target or its daemon is gone. The batch stopped, and the item holds the exception.

[Declaring type](#libtmux-batchstate) · [Source](../src/BatchState.php#L13)

<a id="libtmux-batchstate-unknown"></a>

### `LibTmux\BatchState::Unknown`

```php
case Unknown = 'unknown'
```

The command was started but its whole reply never arrived, so tmux may have run it. The batch stopped.

[Declaring type](#libtmux-batchstate) · [Source](../src/BatchState.php#L17)

<a id="libtmux-batchstate-unstarted"></a>

### `LibTmux\BatchState::Unstarted`

```php
case Unstarted = 'unstarted'
```

The command was not sent. Its own error, or the error of an earlier item, says why.

[Declaring type](#libtmux-batchstate) · [Source](../src/BatchState.php#L15)

<a id="libtmux-exception-cancelled"></a>

### `LibTmux\Exception\Cancelled`

```php
class Cancelled extends TransportFailure
```

The caller cancelled an operation. Inspect the dispatch state before repeating an action.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/Cancelled.php#L8)

<a id="libtmux-exception-cancelledbeforedispatch"></a>

### `LibTmux\Exception\CancelledBeforeDispatch`

```php
final class CancelledBeforeDispatch extends Cancelled
```

Cancellation stopped the operation before its command was sent.

[`LibTmux\Exception\Cancelled`](#libtmux-exception-cancelled) · [Source](../src/Exception/CancelledBeforeDispatch.php#L8)

<a id="libtmux-exception-commandfailed"></a>

### `LibTmux\Exception\CommandFailed`

```php
final class CommandFailed extends TransportFailure
```

The tmux client replied with an unsuccessful status. Inspect [`self::diagnostics()`](#libtmux-exception-commandfailed-diagnostics) for stdout and stderr.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/CommandFailed.php#L10)

<a id="libtmux-exception-commandfailed-construct"></a>

### `LibTmux\Exception\CommandFailed::__construct`

```php
public function __construct(
        string $message,
        int $exitCode,
        private readonly string $stdout,
        private readonly string $stderr,
        ?int $terminationSignal = null,
        DispatchState $dispatch = DispatchState::Replied,
    )
```

Created by [`\LibTmux\Server`](#libtmux-server) from an unsuccessful reply.

[Declaring type](#libtmux-exception-commandfailed) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Exception/CommandFailed.php#L13)

<a id="libtmux-exception-commandfailed-diagnostics"></a>

### `LibTmux\Exception\CommandFailed::diagnostics`

```php
public function diagnostics(): array
```

Return what the failed command wrote to stdout and stderr.

```php
/**
 * @return array{stdout: string, stderr: string}
 */
```

[Declaring type](#libtmux-exception-commandfailed) · [Source](../src/Exception/CommandFailed.php#L29)

<a id="libtmux-exception-endpointunavailable"></a>

### `LibTmux\Exception\EndpointUnavailable`

```php
final class EndpointUnavailable extends TransportFailure
```

The selected endpoint cannot be used. Check its executable, socket and whether the handle is still open.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/EndpointUnavailable.php#L8)

<a id="libtmux-exception-incompletesnapshot"></a>

### `LibTmux\Exception\IncompleteSnapshot`

```php
final class IncompleteSnapshot extends RuntimeException
```

The captured rows disagree about membership. Inspect the snapshot diagnostics and request a fresh observation.

[Source](../src/Exception/IncompleteSnapshot.php#L10)

<a id="libtmux-exception-multiplematchesexception"></a>

### `LibTmux\Exception\MultipleMatchesException`

```php
final class MultipleMatchesException extends RuntimeException
```

A selection required at most one row and found several. Refine the predicate or inspect [`\LibTmux\Query\Selection::toArray()`](#libtmux-query-selection-toarray).

[Source](../src/Exception/MultipleMatchesException.php#L10)

<a id="libtmux-exception-nomatchexception"></a>

### `LibTmux\Exception\NoMatchException`

```php
final class NoMatchException extends RuntimeException
```

A selection required one row and found none. Use [`\LibTmux\Query\Selection::oneOrNull()`](#libtmux-query-selection-oneornull) when an empty result is expected.

[Source](../src/Exception/NoMatchException.php#L10)

<a id="libtmux-exception-outputlimitexceeded"></a>

### `LibTmux\Exception\OutputLimitExceeded`

```php
final class OutputLimitExceeded extends TransportFailure
```

A child pipe exceeded its byte budget. Inspect the dispatch state before retrying the command.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/OutputLimitExceeded.php#L8)

<a id="libtmux-exception-outputlost"></a>

### `LibTmux\Exception\OutputLost`

```php
final class OutputLost extends TransportFailure
```

The output subscription ended. See [`self::$reason`](#libtmux-exception-outputlost-property-reason) for the cause and recovery.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/OutputLost.php#L10)

<a id="libtmux-exception-outputlost-property-reason"></a>

### `LibTmux\Exception\OutputLost::$reason`

```php
public readonly string $reason
```

Why the output subscription ended. Later reads report the same loss, even after close().

- `disconnected` — The control stream ended or its client stopped running.
- `overflow` — A reader queue, wire record or shared pending-byte budget exceeded its [limit](#libtmux-outputsubscription).
- `paused` — tmux paused output. A later continue cannot restore the missing interval.
- `protocol` — A malformed record or free-form notification, such as a client status message, made the next record boundary uncertain.
- `session-changed` — The control client reported a different session.
- `unavailable` — The shared observer failed to start. Its initiating caller receives the original failure.
- `unverified-client` — The observer could not verify the target or the attached client's identity, session or flags.

A session switch can surface as `session-changed` or `unverified-client`, depending
on which check detects it first. Future releases may add reasons. Recover from any
value by taking a fresh snapshot, capturing the current screen and subscribing again.

[Declaring type](#libtmux-exception-outputlost) · [Source](../src/Exception/OutputLost.php#L29)

<a id="libtmux-exception-panedied"></a>

### `LibTmux\Exception\PaneDied`

```php
final class PaneDied extends RuntimeException
```

The program exited before input or a screen match. Read its final screen with [`\LibTmux\PaneTarget::capture()`](#libtmux-panetarget-capture).

[Source](../src/Exception/PaneDied.php#L10)

<a id="libtmux-exception-programclosed"></a>

### `LibTmux\Exception\ProgramClosed`

```php
final class ProgramClosed extends RuntimeException
```

The job closed before it collected a terminal result.

[Source](../src/Exception/ProgramClosed.php#L10)

<a id="libtmux-exception-programstartfailed"></a>

### `LibTmux\Exception\ProgramStartFailed`

```php
final class ProgramStartFailed extends TransportFailure
```

A private job may still exist. Reconcile this operation before trying to launch another.
Until then it keeps its place among the six open jobs that one server handle has room for.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/ProgramStartFailed.php#L17)

<a id="libtmux-exception-programstartfailed-property-operationtoken"></a>

### `LibTmux\Exception\ProgramStartFailed::$operationToken`

```php
public readonly string $operationToken
```

Identifies the launch. Its private session is named `libtmux-job-<token>`.

[Declaring type](#libtmux-exception-programstartfailed) · [Source](../src/Exception/ProgramStartFailed.php#L27)

<a id="libtmux-exception-programstartfailed-property-program"></a>

### `LibTmux\Exception\ProgramStartFailed::$program`

```php
public readonly DispatchState $program
```

How far the program got. `NotStarted` means that it was not released to run.

[Declaring type](#libtmux-exception-programstartfailed) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Exception/ProgramStartFailed.php#L29)

<a id="libtmux-exception-programstartfailed-property-staging"></a>

### `LibTmux\Exception\ProgramStartFailed::$staging`

```php
public readonly DispatchState $staging
```

How far tmux got with creating the private session.

[Declaring type](#libtmux-exception-programstartfailed) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Exception/ProgramStartFailed.php#L28)

<a id="libtmux-exception-programstartfailed-recover"></a>

### `LibTmux\Exception\ProgramStartFailed::recover`

```php
public function recover(Deadline $deadline, ?callable $cancelled = null): ?ProgramJob
```

Return the original job, or null when its program never started and its staging session is gone.
A released program may already have exited. Recovering never launches it again.
A daemon that has stopped took the session with it. If the program was released, close the returned job to end it.
Concurrent callers share the confirmed outcome. Each caller can stop waiting independently.

A call that throws can be repeated. It keeps throwing once another client has changed the job's pane, window or session.
Closing the server then removes what is left, with every other session on it.

Throws [`self`](#libtmux-exception-programstartfailed). Recovery stopped or the original operation still cannot be proved. Keep its token and both dispatch states.

```php
/**
 * @param Deadline $deadline When the call must finish.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 */
```

[Declaring type](#libtmux-exception-programstartfailed) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\ProgramJob`](#libtmux-programjob) · [Source](../src/Exception/ProgramStartFailed.php#L49)

<a id="libtmux-exception-programstatusunavailable"></a>

### `LibTmux\Exception\ProgramStatusUnavailable`

```php
final class ProgramStatusUnavailable extends TransportFailure
```

The retained pane has no attributable exit code or termination signal.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/ProgramStatusUnavailable.php#L8)

<a id="libtmux-exception-stalereference"></a>

### `LibTmux\Exception\StaleReference`

```php
final class StaleReference extends TransportFailure
```

The daemon or its verified socket changed. Take a fresh snapshot and select the intended target again.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/StaleReference.php#L8)

<a id="libtmux-exception-targetgone"></a>

### `LibTmux\Exception\TargetGone`

```php
final class TargetGone extends TransportFailure
```

The exact target pane has disappeared. Select a pane from a fresh snapshot.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/TargetGone.php#L8)

<a id="libtmux-exception-timedout"></a>

### `LibTmux\Exception\TimedOut`

```php
final class TimedOut extends TransportFailure
```

The monotonic deadline expired. Inspect the dispatch state before repeating an action.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/TimedOut.php#L8)

<a id="libtmux-exception-transportfailure"></a>

### `LibTmux\Exception\TransportFailure`

```php
class TransportFailure extends RuntimeException
```

The transport lost or refused a command. Its dispatch state records whether an effect may already have occurred.

[Source](../src/Exception/TransportFailure.php#L12)

<a id="libtmux-exception-transportfailure-property-dispatch"></a>

### `LibTmux\Exception\TransportFailure::$dispatch`

```php
public readonly DispatchState $dispatch = DispatchState::NotStarted
```

How far the command got, which tells you whether it may have taken effect.

[Declaring type](#libtmux-exception-transportfailure) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Exception/TransportFailure.php#L23)

<a id="libtmux-exception-transportfailure-property-exitcode"></a>

### `LibTmux\Exception\TransportFailure::$exitCode`

```php
public readonly ?int $exitCode = null
```

The exit code of the process that ran the command, or null when none was observed.

[Declaring type](#libtmux-exception-transportfailure) · [Source](../src/Exception/TransportFailure.php#L24)

<a id="libtmux-exception-transportfailure-property-terminationsignal"></a>

### `LibTmux\Exception\TransportFailure::$terminationSignal`

```php
public readonly ?int $terminationSignal = null
```

The number of the signal that ended the process, or null when none was observed.

[Declaring type](#libtmux-exception-transportfailure) · [Source](../src/Exception/TransportFailure.php#L25)

<a id="libtmux-exception-transportfailure-construct"></a>

### `LibTmux\Exception\TransportFailure::__construct`

```php
public function __construct(
        string $message,
        public readonly DispatchState $dispatch = DispatchState::NotStarted,
        public readonly ?int $exitCode = null,
        public readonly ?int $terminationSignal = null,
        ?Throwable $previous = null,
    )
```

A custom [`\LibTmux\Transport\CommandRunner`](#libtmux-transport-commandrunner) throws this when it cannot send a command or loses its reply.

```php
/**
 * @param DispatchState $dispatch How far the command got, which tells you whether it may have taken effect.
 * @param ?int $exitCode The exit code of the process that ran the command, or null when none was observed.
 * @param ?int $terminationSignal The number of the signal that ended the process, or null when none was observed.
 */
```

[Declaring type](#libtmux-exception-transportfailure) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Exception/TransportFailure.php#L21)

<a id="libtmux-exception-unloadedfield"></a>

### `LibTmux\Exception\UnloadedField`

```php
final class UnloadedField extends RuntimeException
```

The requested native field was omitted from this observation. Capture it in a new snapshot.

[Source](../src/Exception/UnloadedField.php#L10)

<a id="libtmux-exception-unreapedchild"></a>

### `LibTmux\Exception\UnreapedChild`

```php
final class UnreapedChild extends TransportFailure
```

Cleanup reached its deadline while a child process was still running.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/UnreapedChild.php#L10)

<a id="libtmux-exception-unreapedchild-property-pid"></a>

### `LibTmux\Exception\UnreapedChild::$pid`

```php
public readonly int $pid
```

The process ID of the child that was still running.

[Declaring type](#libtmux-exception-unreapedchild) · [Source](../src/Exception/UnreapedChild.php#L17)

<a id="libtmux-exception-unreapedchild-construct"></a>

### `LibTmux\Exception\UnreapedChild::__construct`

```php
public function __construct(public readonly int $pid)
```

Created by the library when it closes a child process.

```php
/**
 * @param int $pid The process ID of the child that was still running.
 */
```

[Declaring type](#libtmux-exception-unreapedchild) · [Source](../src/Exception/UnreapedChild.php#L17)

<a id="libtmux-exception-unrepresentablefilter"></a>

### `LibTmux\Exception\UnrepresentableFilter`

```php
final class UnrepresentableFilter extends InvalidArgumentException
```

The chosen saved-filter profile cannot express this predicate or operand. Use a supported filter or evaluate it in PHP.

[Source](../src/Exception/UnrepresentableFilter.php#L10)

<a id="libtmux-exception-unsupportedfeature"></a>

### `LibTmux\Exception\UnsupportedFeature`

```php
final class UnsupportedFeature extends TransportFailure
```

The selected engine or daemon release cannot perform the operation.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/UnsupportedFeature.php#L8)

<a id="libtmux-exception-unsupportedfield"></a>

### `LibTmux\Exception\UnsupportedField`

```php
final class UnsupportedField extends RuntimeException
```

The captured tmux release predates the requested native field.

[Source](../src/Exception/UnsupportedField.php#L10)

<a id="libtmux-exception-unsupportedpushdown"></a>

### `LibTmux\Exception\UnsupportedPushdown`

```php
final class UnsupportedPushdown extends RuntimeException
```

The query requires native evaluation that its plan cannot provide. Inspect [`\LibTmux\Query\PaneQuery::explain()`](#libtmux-query-panequery-explain).

[Source](../src/Exception/UnsupportedPushdown.php#L10)

<a id="libtmux-exception-unsupportedversion"></a>

### `LibTmux\Exception\UnsupportedVersion`

```php
final class UnsupportedVersion extends TransportFailure
```

The client or daemon release is below the supported floor.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/UnsupportedVersion.php#L8)

<a id="libtmux-exception-unverifiabletarget"></a>

### `LibTmux\Exception\UnverifiableTarget`

```php
final class UnverifiableTarget extends TransportFailure
```

The server cannot establish the observed target's identity. Obtain a new verifiable observation.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/UnverifiableTarget.php#L8)

<a id="libtmux-exception-wrongorigin"></a>

### `LibTmux\Exception\WrongOrigin`

```php
final class WrongOrigin extends TransportFailure
```

The reference belongs to a different endpoint. Use the originating server.

[`LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure) · [Source](../src/Exception/WrongOrigin.php#L8)

<a id="libtmux-model-client"></a>

### `LibTmux\Model\Client`

```php
final readonly class Client extends Observation
```

A tmux client, as one snapshot recorded it.

[`LibTmux\Model\Observation`](#libtmux-model-observation) · [Source](../src/Model/Client.php#L10)

<a id="libtmux-model-client-property-created"></a>

### `LibTmux\Model\Client::$created`

```php
public int $created
```

When the client connected, in seconds since the Unix epoch.

[Declaring type](#libtmux-model-client) · [Source](../src/Model/Client.php#L19)

<a id="libtmux-model-client-property-name"></a>

### `LibTmux\Model\Client::$name`

```php
public string $name
```

The path of the client's terminal, or `client-` and its process ID when it has no terminal.

[Declaring type](#libtmux-model-client) · [Source](../src/Model/Client.php#L13)

<a id="libtmux-model-client-property-pid"></a>

### `LibTmux\Model\Client::$pid`

```php
public int $pid
```

The process ID of the client.

[Declaring type](#libtmux-model-client) · [Source](../src/Model/Client.php#L17)

<a id="libtmux-model-client-property-sessionid"></a>

### `LibTmux\Model\Client::$sessionId`

```php
public ?SessionId $sessionId
```

The session that the client is attached to, or null when it has none.

[Declaring type](#libtmux-model-client) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/Model/Client.php#L21)

<a id="libtmux-model-client-property-tty"></a>

### `LibTmux\Model\Client::$tty`

```php
public string $tty
```

The path of the client's terminal, or an empty string when it has no terminal.

[Declaring type](#libtmux-model-client) · [Source](../src/Model/Client.php#L15)

<a id="libtmux-model-client-session"></a>

### `LibTmux\Model\Client::session`

```php
public function session(): ?Session
```

Return the attached session from this snapshot, or null when the client has no session.

See [`Snapshot::sessionById()`](#libtmux-snapshot-sessionbyid).

[Declaring type](#libtmux-model-client) · [`LibTmux\Model\Session`](#libtmux-model-session) · [Source](../src/Model/Client.php#L43)

<a id="libtmux-model-floatingplacement"></a>

### `LibTmux\Model\FloatingPlacement`

```php
final readonly class FloatingPlacement
```

The position of a floating pane: its geometry, its stacking order and whether it is modal.

[Source](../src/Model/FloatingPlacement.php#L8)

<a id="libtmux-model-floatingplacement-property-geometry"></a>

### `LibTmux\Model\FloatingPlacement::$geometry`

```php
public Geometry $geometry
```

The size of the pane and its position in the window.

[Declaring type](#libtmux-model-floatingplacement) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [Source](../src/Model/FloatingPlacement.php#L17)

<a id="libtmux-model-floatingplacement-property-modal"></a>

### `LibTmux\Model\FloatingPlacement::$modal`

```php
public bool $modal
```

Whether the pane is modal. tmux keeps a modal pane active and blocks the other panes.

[Declaring type](#libtmux-model-floatingplacement) · [Source](../src/Model/FloatingPlacement.php#L17)

<a id="libtmux-model-floatingplacement-property-z"></a>

### `LibTmux\Model\FloatingPlacement::$z`

```php
public int $z
```

The stacking order among floating panes, where 0 is the front.

[Declaring type](#libtmux-model-floatingplacement) · [Source](../src/Model/FloatingPlacement.php#L17)

<a id="libtmux-model-floatingplacement-construct"></a>

### `LibTmux\Model\FloatingPlacement::__construct`

```php
public function __construct(public Geometry $geometry, public bool $modal, public int $z)
```

Created by [`\LibTmux\Server::snapshot()`](#libtmux-server-snapshot) for each floating pane.

```php
/**
 * @param Geometry $geometry The size of the pane and its position in the window.
 * @param bool $modal Whether the pane is modal. tmux keeps a modal pane active and blocks the other panes.
 * @param int $z The stacking order among floating panes, where 0 is the front.
 */
```

[Declaring type](#libtmux-model-floatingplacement) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [Source](../src/Model/FloatingPlacement.php#L17)

<a id="libtmux-model-geometry"></a>

### `LibTmux\Model\Geometry`

```php
final readonly class Geometry
```

A width, a height and the position of the top-left corner, all in terminal cells.

[Source](../src/Model/Geometry.php#L10)

<a id="libtmux-model-geometry-property-height"></a>

### `LibTmux\Model\Geometry::$height`

```php
public int $height
```

The number of rows, at least 1.

[Declaring type](#libtmux-model-geometry) · [Source](../src/Model/Geometry.php#L22)

<a id="libtmux-model-geometry-property-left"></a>

### `LibTmux\Model\Geometry::$left`

```php
public int $left
```

The column of the left edge in the window. The first column is 0.

[Declaring type](#libtmux-model-geometry) · [Source](../src/Model/Geometry.php#L23)

<a id="libtmux-model-geometry-property-top"></a>

### `LibTmux\Model\Geometry::$top`

```php
public int $top
```

The row of the top edge in the window. The first row is 0.

[Declaring type](#libtmux-model-geometry) · [Source](../src/Model/Geometry.php#L24)

<a id="libtmux-model-geometry-property-width"></a>

### `LibTmux\Model\Geometry::$width`

```php
public int $width
```

The number of columns, at least 1.

[Declaring type](#libtmux-model-geometry) · [Source](../src/Model/Geometry.php#L21)

<a id="libtmux-model-geometry-construct"></a>

### `LibTmux\Model\Geometry::__construct`

```php
public function __construct(
        public int $width,
        public int $height,
        public int $left,
        public int $top,
    )
```

Created by [`Layout::parse()`](#libtmux-model-layout-parse) and [`\LibTmux\Server::snapshot()`](#libtmux-server-snapshot).

```php
/**
 * @param int $width The number of columns, at least 1.
 * @param int $height The number of rows, at least 1.
 * @param int $left The column of the left edge in the window. The first column is 0.
 * @param int $top The row of the top edge in the window. The first row is 0.
 */
```

[Declaring type](#libtmux-model-geometry) · [Source](../src/Model/Geometry.php#L20)

<a id="libtmux-model-id"></a>

### `LibTmux\Model\Id`

```php
abstract readonly class Id implements Stringable
```

A checked tmux ID: a prefix character and a number, such as `%1`.

[Source](../src/Model/Id.php#L13)

<a id="libtmux-model-id-property-value"></a>

### `LibTmux\Model\Id::$value`

```php
public string $value
```

The ID as tmux writes it, such as `%1`.

[Declaring type](#libtmux-model-id) · [Source](../src/Model/Id.php#L22)

<a id="libtmux-model-id-construct"></a>

### `LibTmux\Model\Id::__construct`

```php
final public function __construct(public string $value)
```

Check how the ID is written, without asking tmux. An invalid ID throws `InvalidArgumentException`.

```php
/**
 * @param string $value The ID as tmux writes it, such as `%1`.
 */
```

[Declaring type](#libtmux-model-id) · [Source](../src/Model/Id.php#L22)

<a id="libtmux-model-id-tostring"></a>

### `LibTmux\Model\Id::__toString`

```php
final public function __toString(): string
```

Return the ID as tmux writes it.

[Declaring type](#libtmux-model-id) · [Source](../src/Model/Id.php#L35)

<a id="libtmux-model-layout"></a>

### `LibTmux\Model\Layout`

```php
final readonly class Layout
```

A window layout: tmux's own string, and the tree of cells it describes.

[Source](../src/Model/Layout.php#L11)

<a id="libtmux-model-layout-property-floating"></a>

### `LibTmux\Model\Layout::$floating`

```php
public array $floating
```

The cells of the floating panes, from front to back. Empty when every pane is tiled.

```php
/**
 * @var list<LayoutCell>
 */
```

[Declaring type](#libtmux-model-layout) · [Source](../src/Model/Layout.php#L23)

<a id="libtmux-model-layout-property-raw"></a>

### `LibTmux\Model\Layout::$raw`

```php
public string $raw
```

The layout string that the tree was read from.

[Declaring type](#libtmux-model-layout) · [Source](../src/Model/Layout.php#L31)

<a id="libtmux-model-layout-property-root"></a>

### `LibTmux\Model\Layout::$root`

```php
public LayoutCell $root
```

The outermost cell of the tree, with floating panes included.

[Declaring type](#libtmux-model-layout) · [`LibTmux\Model\LayoutCell`](#libtmux-model-layoutcell) · [Source](../src/Model/Layout.php#L31)

<a id="libtmux-model-layout-property-tiledroot"></a>

### `LibTmux\Model\Layout::$tiledRoot`

```php
public ?LayoutCell $tiledRoot
```

The tree without its floating panes, or null when every pane floats.
A split that is left with one cell is replaced by that cell.

[Declaring type](#libtmux-model-layout) · [`LibTmux\Model\LayoutCell`](#libtmux-model-layoutcell) · [Source](../src/Model/Layout.php#L17)

<a id="libtmux-model-layout-construct"></a>

### `LibTmux\Model\Layout::__construct`

```php
public function __construct(public string $raw, public LayoutCell $root)
```

Created by [`self::parse()`](#libtmux-model-layout-parse).

```php
/**
 * @param string $raw The layout string that the tree was read from.
 * @param LayoutCell $root The outermost cell of the tree, with floating panes included.
 */
```

[Declaring type](#libtmux-model-layout) · [`LibTmux\Model\LayoutCell`](#libtmux-model-layoutcell) · [Source](../src/Model/Layout.php#L31)

<a id="libtmux-model-layout-parse"></a>

### `LibTmux\Model\Layout::parse`

```php
public static function parse(string $bytes, bool $modern = false): self
```

Read a layout string, and check its checksum when it has one. Set `modern` for a layout that tmux 3.8 or later wrote.

Throws [`UnexpectedValueException`](https://www.php.net/class.unexpectedvalueexception). The string is not a valid layout, or its checksum differs.

Example [`examples/layout.php`](../examples/layout.php).

```php
/**
 * @param string $bytes The layout, as `window_layout` reports it.
 * @param bool $modern Also accept the format of tmux 3.8, which can hold floating panes.
 */
```

[Declaring type](#libtmux-model-layout) · [`LibTmux\Model\Layout`](#libtmux-model-layout) · [Source](../src/Model/Layout.php#L47)

<a id="libtmux-model-layoutcell"></a>

### `LibTmux\Model\LayoutCell`

```php
final readonly class LayoutCell
```

A cell of a window layout. It holds a pane, or the cells that share its space.

[Source](../src/Model/LayoutCell.php#L8)

<a id="libtmux-model-layoutcell-property-children"></a>

### `LibTmux\Model\LayoutCell::$children`

```php
public array $children = []
```

The cells inside a split. Empty for a pane.

[Declaring type](#libtmux-model-layoutcell) · [Source](../src/Model/LayoutCell.php#L23)

<a id="libtmux-model-layoutcell-property-geometry"></a>

### `LibTmux\Model\LayoutCell::$geometry`

```php
public Geometry $geometry
```

The size of the cell and its position in the window.

[Declaring type](#libtmux-model-layoutcell) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [Source](../src/Model/LayoutCell.php#L21)

<a id="libtmux-model-layoutcell-property-paneid"></a>

### `LibTmux\Model\LayoutCell::$paneId`

```php
public ?PaneId $paneId
```

The pane in the cell, or null when the cell is split.

[Declaring type](#libtmux-model-layoutcell) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/Model/LayoutCell.php#L22)

<a id="libtmux-model-layoutcell-property-type"></a>

### `LibTmux\Model\LayoutCell::$type`

```php
public string $type
```

`pane`, `horizontal` for cells side by side, or `vertical` for cells above each other.

[Declaring type](#libtmux-model-layoutcell) · [Source](../src/Model/LayoutCell.php#L20)

<a id="libtmux-model-layoutcell-property-z"></a>

### `LibTmux\Model\LayoutCell::$z`

```php
public ?int $z = null
```

The stacking order of a floating pane, where 0 is the front. Null for a tiled pane or a split.

[Declaring type](#libtmux-model-layoutcell) · [Source](../src/Model/LayoutCell.php#L24)

<a id="libtmux-model-layoutcell-construct"></a>

### `LibTmux\Model\LayoutCell::__construct`

```php
public function __construct(
        public string $type,
        public Geometry $geometry,
        public ?PaneId $paneId,
        public array $children = [],
        public ?int $z = null,
    )
```

Created by [`Layout::parse()`](#libtmux-model-layout-parse).

```php
/**
 * @param string $type `pane`, `horizontal` for cells side by side, or `vertical` for cells above each other.
 * @param Geometry $geometry The size of the cell and its position in the window.
 * @param ?PaneId $paneId The pane in the cell, or null when the cell is split.
 * @param list<self> $children The cells inside a split. Empty for a pane.
 * @param ?int $z The stacking order of a floating pane, where 0 is the front. Null for a tiled pane or a split.
 */
```

[Declaring type](#libtmux-model-layoutcell) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/Model/LayoutCell.php#L19)

<a id="libtmux-model-observation"></a>

### `LibTmux\Model\Observation`

```php
abstract readonly class Observation
```

The base of every object in a snapshot. Read a tmux format by name with [`self::value()`](#libtmux-model-observation-value).

[Source](../src/Model/Observation.php#L16)

<a id="libtmux-model-observation-value"></a>

### `LibTmux\Model\Observation::value`

```php
public function value(string $field): string|int|bool|null
```

Read a native format from this observation by its tmux token.

Throws [`UnsupportedField`](#libtmux-exception-unsupportedfield). The captured daemon predates the field.

Throws [`UnloadedField`](#libtmux-exception-unloadedfield). Take a new snapshot that includes the omitted field.

```php
/**
 * @param string $field The tmux format name, such as `pane_width`.
 */
```

[Declaring type](#libtmux-model-observation) · [Source](../src/Model/Observation.php#L31)

<a id="libtmux-model-pane"></a>

### `LibTmux\Model\Pane`

```php
final readonly class Pane extends Observation
```

A pane, as one snapshot recorded it. Give its `ref` to [`\LibTmux\Server::pane()`](#libtmux-server-pane) to send input or capture it.

[`LibTmux\Model\Observation`](#libtmux-model-observation) · [Source](../src/Model/Pane.php#L11)

<a id="libtmux-model-pane-property-active"></a>

### `LibTmux\Model\Pane::$active`

```php
public bool $active
```

Whether the pane is the active pane of its window.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L24)

<a id="libtmux-model-pane-property-currentcommand"></a>

### `LibTmux\Model\Pane::$currentCommand`

```php
public string $currentCommand
```

The program in the foreground of the pane. When tmux cannot tell, the program that the pane was started with.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L30)

<a id="libtmux-model-pane-property-dead"></a>

### `LibTmux\Model\Pane::$dead`

```php
public bool $dead
```

Whether the pane's program has exited while tmux kept the pane open.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L26)

<a id="libtmux-model-pane-property-height"></a>

### `LibTmux\Model\Pane::$height`

```php
public int $height
```

The height of the pane in rows.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L22)

<a id="libtmux-model-pane-property-id"></a>

### `LibTmux\Model\Pane::$id`

```php
public PaneId $id
```

The pane's ID. tmux keeps it for the life of the pane.

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/Model/Pane.php#L14)

<a id="libtmux-model-pane-property-placement"></a>

### `LibTmux\Model\Pane::$placement`

```php
public TiledPlacement|FloatingPlacement $placement
```

Where the pane is in its window. The library reads floating panes on tmux 3.8 and later.

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\TiledPlacement`](#libtmux-model-tiledplacement) · [`LibTmux\Model\FloatingPlacement`](#libtmux-model-floatingplacement) · [Source](../src/Model/Pane.php#L32)

<a id="libtmux-model-pane-property-ref"></a>

### `LibTmux\Model\Pane::$ref`

```php
public PaneRef $ref
```

A reference to this pane on this tmux server, for [`\LibTmux\Server::pane()`](#libtmux-server-pane).

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\PaneRef`](#libtmux-model-paneref) · [Source](../src/Model/Pane.php#L18)

<a id="libtmux-model-pane-property-title"></a>

### `LibTmux\Model\Pane::$title`

```php
public string $title
```

The pane's title. The program in the pane can change it.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L28)

<a id="libtmux-model-pane-property-width"></a>

### `LibTmux\Model\Pane::$width`

```php
public int $width
```

The width of the pane in columns.

[Declaring type](#libtmux-model-pane) · [Source](../src/Model/Pane.php#L20)

<a id="libtmux-model-pane-property-windowid"></a>

### `LibTmux\Model\Pane::$windowId`

```php
public WindowId $windowId
```

The ID of the window that holds the pane.

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [Source](../src/Model/Pane.php#L16)

<a id="libtmux-model-pane-placementkind"></a>

### `LibTmux\Model\Pane::placementKind`

```php
public function placementKind(): PlacementKind
```

Return whether the pane is tiled or floating.

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\PlacementKind`](#libtmux-model-placementkind) · [Source](../src/Model/Pane.php#L57)

<a id="libtmux-model-pane-window"></a>

### `LibTmux\Model\Pane::window`

```php
public function window(): Window
```

Look up this pane's physical window in the same snapshot.

See [`Snapshot::windowById()`](#libtmux-snapshot-windowbyid).

[Declaring type](#libtmux-model-pane) · [`LibTmux\Model\Window`](#libtmux-model-window) · [Source](../src/Model/Pane.php#L67)

<a id="libtmux-model-paneid"></a>

### `LibTmux\Model\PaneId`

```php
final readonly class PaneId extends Id
```

A pane ID, such as `%1`.

[`LibTmux\Model\Id`](#libtmux-model-id) · [Source](../src/Model/PaneId.php#L8)

<a id="libtmux-model-paneref"></a>

### `LibTmux\Model\PaneRef`

```php
final readonly class PaneRef
```

A pane observed on a tmux endpoint. It is rejected after another daemon takes over the endpoint.

[Source](../src/Model/PaneRef.php#L8)

<a id="libtmux-model-paneref-property-generation"></a>

### `LibTmux\Model\PaneRef::$generation`

```php
public string $generation
```

Identifies the tmux daemon that was observed. A replacement daemon has another value.

[Declaring type](#libtmux-model-paneref) · [Source](../src/Model/PaneRef.php#L20)

<a id="libtmux-model-paneref-property-id"></a>

### `LibTmux\Model\PaneRef::$id`

```php
public PaneId $id
```

The ID of the observed pane.

[Declaring type](#libtmux-model-paneref) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/Model/PaneRef.php#L20)

<a id="libtmux-model-paneref-property-leaseid"></a>

### `LibTmux\Model\PaneRef::$leaseId`

```php
public ?string $leaseId = null
```

Identifies the pinned socket, or null when it could not be pinned. Without it, the server refuses the reference.

[Declaring type](#libtmux-model-paneref) · [Source](../src/Model/PaneRef.php#L20)

<a id="libtmux-model-paneref-property-origin"></a>

### `LibTmux\Model\PaneRef::$origin`

```php
public string $origin
```

A hash of how the server selected its socket. A server that selects another one refuses the reference.

[Declaring type](#libtmux-model-paneref) · [Source](../src/Model/PaneRef.php#L20)

<a id="libtmux-model-paneref-construct"></a>

### `LibTmux\Model\PaneRef::__construct`

```php
public function __construct(public PaneId $id, public string $origin, public string $generation, public ?string $leaseId = null)
```

Created by the library. Read it from [`Pane::$ref`](#libtmux-model-pane-property-ref).

```php
/**
 * @param PaneId $id The ID of the observed pane.
 * @param string $origin A hash of how the server selected its socket. A server that selects another one refuses the
 *     reference.
 * @param string $generation Identifies the tmux daemon that was observed. A replacement daemon has another value.
 * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, the server
 *     refuses the reference.
 */
```

[Declaring type](#libtmux-model-paneref) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/Model/PaneRef.php#L20)

<a id="libtmux-model-panerow"></a>

### `LibTmux\Model\PaneRow`

```php
final readonly class PaneRow
```

A pane where it appears in a session. A pane in a window linked twice has two rows.

[Source](../src/Model/PaneRow.php#L8)

<a id="libtmux-model-panerow-property-link"></a>

### `LibTmux\Model\PaneRow::$link`

```php
public WindowLink $link
```

The session and index at which the pane appears.

[Declaring type](#libtmux-model-panerow) · [`LibTmux\Model\WindowLink`](#libtmux-model-windowlink) · [Source](../src/Model/PaneRow.php#L16)

<a id="libtmux-model-panerow-property-pane"></a>

### `LibTmux\Model\PaneRow::$pane`

```php
public Pane $pane
```

The pane. All rows of one pane hold the same object.

[Declaring type](#libtmux-model-panerow) · [`LibTmux\Model\Pane`](#libtmux-model-pane) · [Source](../src/Model/PaneRow.php#L16)

<a id="libtmux-model-panerow-construct"></a>

### `LibTmux\Model\PaneRow::__construct`

```php
public function __construct(public WindowLink $link, public Pane $pane)
```

Created by [`\LibTmux\Server::snapshot()`](#libtmux-server-snapshot).

```php
/**
 * @param WindowLink $link The session and index at which the pane appears.
 * @param Pane $pane The pane. All rows of one pane hold the same object.
 */
```

[Declaring type](#libtmux-model-panerow) · [`LibTmux\Model\WindowLink`](#libtmux-model-windowlink) · [`LibTmux\Model\Pane`](#libtmux-model-pane) · [Source](../src/Model/PaneRow.php#L16)

<a id="libtmux-model-placementkind"></a>

### `LibTmux\Model\PlacementKind`

```php
enum PlacementKind: string
```

Whether a pane is tiled or floating.

[Source](../src/Model/PlacementKind.php#L8)

<a id="libtmux-model-placementkind-floating"></a>

### `LibTmux\Model\PlacementKind::Floating`

```php
case Floating = 'floating'
```

The pane lies on top of the tiled panes. The library reads this on tmux 3.8 and later.

[Declaring type](#libtmux-model-placementkind) · [Source](../src/Model/PlacementKind.php#L13)

<a id="libtmux-model-placementkind-tiled"></a>

### `LibTmux\Model\PlacementKind::Tiled`

```php
case Tiled = 'tiled'
```

The pane shares the space of the window with the other tiled panes.

[Declaring type](#libtmux-model-placementkind) · [Source](../src/Model/PlacementKind.php#L11)

<a id="libtmux-model-session"></a>

### `LibTmux\Model\Session`

```php
final readonly class Session extends Observation
```

A session, as one snapshot recorded it.

[`LibTmux\Model\Observation`](#libtmux-model-observation) · [Source](../src/Model/Session.php#L11)

<a id="libtmux-model-session-property-id"></a>

### `LibTmux\Model\Session::$id`

```php
public SessionId $id
```

The session's ID. tmux keeps it for the life of the session.

[Declaring type](#libtmux-model-session) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/Model/Session.php#L14)

<a id="libtmux-model-session-property-name"></a>

### `LibTmux\Model\Session::$name`

```php
public string $name
```

The session's name when the snapshot was taken.

[Declaring type](#libtmux-model-session) · [Source](../src/Model/Session.php#L18)

<a id="libtmux-model-session-property-ref"></a>

### `LibTmux\Model\Session::$ref`

```php
public SessionRef $ref
```

A reference to this session on this tmux server, for [`\LibTmux\Server::linkObservedWindow()`](#libtmux-server-linkobservedwindow).

[Declaring type](#libtmux-model-session) · [`LibTmux\Model\SessionRef`](#libtmux-model-sessionref) · [Source](../src/Model/Session.php#L16)

<a id="libtmux-model-session-panerows"></a>

### `LibTmux\Model\Session::paneRows`

```php
public function paneRows(): Selection
```

Select pane occurrences on the window links of this observed session.

See [`Snapshot::paneRows()`](#libtmux-snapshot-panerows).

```php
/**
 * @return Selection<PaneRow>
 */
```

[Declaring type](#libtmux-model-session) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Model/Session.php#L38)

<a id="libtmux-model-session-windowlinks"></a>

### `LibTmux\Model\Session::windowLinks`

```php
public function windowLinks(): Selection
```

Select the window occurrences in this session from the same snapshot.

See [`Snapshot::windowLinks()`](#libtmux-snapshot-windowlinks).

```php
/**
 * @return Selection<WindowLink>
 */
```

[Declaring type](#libtmux-model-session) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Model/Session.php#L49)

<a id="libtmux-model-sessionid"></a>

### `LibTmux\Model\SessionId`

```php
final readonly class SessionId extends Id
```

A session ID, such as `$1`.

[`LibTmux\Model\Id`](#libtmux-model-id) · [Source](../src/Model/SessionId.php#L8)

<a id="libtmux-model-sessionref"></a>

### `LibTmux\Model\SessionRef`

```php
final readonly class SessionRef
```

A session observed on a tmux endpoint. It is rejected after another daemon takes over the endpoint.

[Source](../src/Model/SessionRef.php#L8)

<a id="libtmux-model-sessionref-property-generation"></a>

### `LibTmux\Model\SessionRef::$generation`

```php
public string $generation
```

Identifies the tmux daemon that was observed. A replacement daemon has another value.

[Declaring type](#libtmux-model-sessionref) · [Source](../src/Model/SessionRef.php#L20)

<a id="libtmux-model-sessionref-property-id"></a>

### `LibTmux\Model\SessionRef::$id`

```php
public SessionId $id
```

The ID of the observed session.

[Declaring type](#libtmux-model-sessionref) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/Model/SessionRef.php#L20)

<a id="libtmux-model-sessionref-property-leaseid"></a>

### `LibTmux\Model\SessionRef::$leaseId`

```php
public ?string $leaseId = null
```

Identifies the pinned socket, or null when it could not be pinned. Without it, the server refuses the reference.

[Declaring type](#libtmux-model-sessionref) · [Source](../src/Model/SessionRef.php#L20)

<a id="libtmux-model-sessionref-property-origin"></a>

### `LibTmux\Model\SessionRef::$origin`

```php
public string $origin
```

A hash of how the server selected its socket. A server that selects another one refuses the reference.

[Declaring type](#libtmux-model-sessionref) · [Source](../src/Model/SessionRef.php#L20)

<a id="libtmux-model-sessionref-construct"></a>

### `LibTmux\Model\SessionRef::__construct`

```php
public function __construct(public SessionId $id, public string $origin, public string $generation, public ?string $leaseId = null)
```

Created by the library. Read it from [`Session::$ref`](#libtmux-model-session-property-ref).

```php
/**
 * @param SessionId $id The ID of the observed session.
 * @param string $origin A hash of how the server selected its socket. A server that selects another one refuses the
 *     reference.
 * @param string $generation Identifies the tmux daemon that was observed. A replacement daemon has another value.
 * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, the server
 *     refuses the reference.
 */
```

[Declaring type](#libtmux-model-sessionref) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/Model/SessionRef.php#L20)

<a id="libtmux-model-tiledplacement"></a>

### `LibTmux\Model\TiledPlacement`

```php
final readonly class TiledPlacement
```

The position of a tiled pane in its window.

[Source](../src/Model/TiledPlacement.php#L8)

<a id="libtmux-model-tiledplacement-property-geometry"></a>

### `LibTmux\Model\TiledPlacement::$geometry`

```php
public Geometry $geometry
```

The size of the pane and its position in the window.

[Declaring type](#libtmux-model-tiledplacement) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [Source](../src/Model/TiledPlacement.php#L15)

<a id="libtmux-model-tiledplacement-construct"></a>

### `LibTmux\Model\TiledPlacement::__construct`

```php
public function __construct(public Geometry $geometry)
```

Created by [`\LibTmux\Server::snapshot()`](#libtmux-server-snapshot) for each tiled pane.

```php
/**
 * @param Geometry $geometry The size of the pane and its position in the window.
 */
```

[Declaring type](#libtmux-model-tiledplacement) · [`LibTmux\Model\Geometry`](#libtmux-model-geometry) · [Source](../src/Model/TiledPlacement.php#L15)

<a id="libtmux-model-window"></a>

### `LibTmux\Model\Window`

```php
final readonly class Window extends Observation
```

A physical window, as one snapshot recorded it. Several sessions can show it through their window links.

[`LibTmux\Model\Observation`](#libtmux-model-observation) · [Source](../src/Model/Window.php#L12)

<a id="libtmux-model-window-property-id"></a>

### `LibTmux\Model\Window::$id`

```php
public WindowId $id
```

The window's ID. tmux keeps it for the life of the window.

[Declaring type](#libtmux-model-window) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [Source](../src/Model/Window.php#L15)

<a id="libtmux-model-window-property-layout"></a>

### `LibTmux\Model\Window::$layout`

```php
public Layout $layout
```

How the window is split when no pane is zoomed. See [`self::visibleLayout()`](#libtmux-model-window-visiblelayout) for what is on screen.

[Declaring type](#libtmux-model-window) · [`LibTmux\Model\Layout`](#libtmux-model-layout) · [Source](../src/Model/Window.php#L25)

<a id="libtmux-model-window-property-name"></a>

### `LibTmux\Model\Window::$name`

```php
public string $name
```

The window's name when the snapshot was taken.

[Declaring type](#libtmux-model-window) · [Source](../src/Model/Window.php#L23)

<a id="libtmux-model-window-property-ref"></a>

### `LibTmux\Model\Window::$ref`

```php
public WindowRef $ref
```

A reference to this window on this tmux server.

See [`\LibTmux\Server::linkObservedWindow()`](#libtmux-server-linkobservedwindow).

[Declaring type](#libtmux-model-window) · [`LibTmux\Model\WindowRef`](#libtmux-model-windowref) · [Source](../src/Model/Window.php#L21)

<a id="libtmux-model-window-panes"></a>

### `LibTmux\Model\Window::panes`

```php
public function panes(): Selection
```

Select the physical panes of this window from the same snapshot.

See [`Snapshot::panes()`](#libtmux-snapshot-panes).

```php
/**
 * @return Selection<Pane>
 */
```

[Declaring type](#libtmux-model-window) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Model/Window.php#L58)

<a id="libtmux-model-window-visiblelayout"></a>

### `LibTmux\Model\Window::visibleLayout`

```php
public function visibleLayout(): Layout
```

Read the displayed layout, including the effect of a zoomed pane.

[Declaring type](#libtmux-model-window) · [`LibTmux\Model\Layout`](#libtmux-model-layout) · [Source](../src/Model/Window.php#L47)

<a id="libtmux-model-window-zoomed"></a>

### `LibTmux\Model\Window::zoomed`

```php
public function zoomed(): bool
```

Whether tmux zoomed a pane when the snapshot was taken.

[Declaring type](#libtmux-model-window) · [Source](../src/Model/Window.php#L41)

<a id="libtmux-model-windowid"></a>

### `LibTmux\Model\WindowId`

```php
final readonly class WindowId extends Id
```

A window ID, such as `@1`.

[`LibTmux\Model\Id`](#libtmux-model-id) · [Source](../src/Model/WindowId.php#L8)

<a id="libtmux-model-windowlink"></a>

### `LibTmux\Model\WindowLink`

```php
final readonly class WindowLink extends Observation
```

A window at one index of one session. A window linked to two sessions has two links.

[`LibTmux\Model\Observation`](#libtmux-model-observation) · [Source](../src/Model/WindowLink.php#L10)

<a id="libtmux-model-windowlink-property-active"></a>

### `LibTmux\Model\WindowLink::$active`

```php
public bool $active
```

Whether the window is the current window of the session.

[Declaring type](#libtmux-model-windowlink) · [Source](../src/Model/WindowLink.php#L19)

<a id="libtmux-model-windowlink-property-index"></a>

### `LibTmux\Model\WindowLink::$index`

```php
public int $index
```

The index of the window in the session.

[Declaring type](#libtmux-model-windowlink) · [Source](../src/Model/WindowLink.php#L17)

<a id="libtmux-model-windowlink-property-sessionid"></a>

### `LibTmux\Model\WindowLink::$sessionId`

```php
public SessionId $sessionId
```

The ID of the session that shows the window.

[Declaring type](#libtmux-model-windowlink) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/Model/WindowLink.php#L15)

<a id="libtmux-model-windowlink-property-windowid"></a>

### `LibTmux\Model\WindowLink::$windowId`

```php
public WindowId $windowId
```

The ID of the linked window.

[Declaring type](#libtmux-model-windowlink) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [Source](../src/Model/WindowLink.php#L13)

<a id="libtmux-model-windowlink-session"></a>

### `LibTmux\Model\WindowLink::session`

```php
public function session(): Session
```

Look up the session of this link in the same snapshot.

[Declaring type](#libtmux-model-windowlink) · [`LibTmux\Model\Session`](#libtmux-model-session) · [Source](../src/Model/WindowLink.php#L41)

<a id="libtmux-model-windowlink-window"></a>

### `LibTmux\Model\WindowLink::window`

```php
public function window(): Window
```

Look up the linked window in the same snapshot.

[Declaring type](#libtmux-model-windowlink) · [`LibTmux\Model\Window`](#libtmux-model-window) · [Source](../src/Model/WindowLink.php#L35)

<a id="libtmux-model-windowref"></a>

### `LibTmux\Model\WindowRef`

```php
final readonly class WindowRef
```

A physical window observed on a tmux endpoint.

[Source](../src/Model/WindowRef.php#L8)

<a id="libtmux-model-windowref-property-generation"></a>

### `LibTmux\Model\WindowRef::$generation`

```php
public string $generation
```

Identifies the tmux daemon that was observed. A replacement daemon has another value.

[Declaring type](#libtmux-model-windowref) · [Source](../src/Model/WindowRef.php#L20)

<a id="libtmux-model-windowref-property-id"></a>

### `LibTmux\Model\WindowRef::$id`

```php
public WindowId $id
```

The ID of the observed window.

[Declaring type](#libtmux-model-windowref) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [Source](../src/Model/WindowRef.php#L20)

<a id="libtmux-model-windowref-property-leaseid"></a>

### `LibTmux\Model\WindowRef::$leaseId`

```php
public ?string $leaseId = null
```

Identifies the pinned socket, or null when it could not be pinned. Without it, the server refuses the reference.

[Declaring type](#libtmux-model-windowref) · [Source](../src/Model/WindowRef.php#L20)

<a id="libtmux-model-windowref-property-origin"></a>

### `LibTmux\Model\WindowRef::$origin`

```php
public string $origin
```

A hash of how the server selected its socket. A server that selects another one refuses the reference.

[Declaring type](#libtmux-model-windowref) · [Source](../src/Model/WindowRef.php#L20)

<a id="libtmux-model-windowref-construct"></a>

### `LibTmux\Model\WindowRef::__construct`

```php
public function __construct(public WindowId $id, public string $origin, public string $generation, public ?string $leaseId = null)
```

Created by the library. Read it from [`Window::$ref`](#libtmux-model-window-property-ref).

```php
/**
 * @param WindowId $id The ID of the observed window.
 * @param string $origin A hash of how the server selected its socket. A server that selects another one refuses the
 *     reference.
 * @param string $generation Identifies the tmux daemon that was observed. A replacement daemon has another value.
 * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, the server
 *     refuses the reference.
 */
```

[Declaring type](#libtmux-model-windowref) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [Source](../src/Model/WindowRef.php#L20)

<a id="libtmux-outputchunk"></a>

### `LibTmux\OutputChunk`

```php
final readonly class OutputChunk
```

A binary fragment from one pane on the current control attachment.

[Source](../src/OutputChunk.php#L10)

<a id="libtmux-outputchunk-property-bytes"></a>

### `LibTmux\OutputChunk::$bytes`

```php
public string $bytes
```

The output as raw bytes. A line can continue in the next chunk of the same pane.

[Declaring type](#libtmux-outputchunk) · [Source](../src/OutputChunk.php#L18)

<a id="libtmux-outputchunk-property-paneid"></a>

### `LibTmux\OutputChunk::$paneId`

```php
public PaneId $paneId
```

The pane that wrote the output.

[Declaring type](#libtmux-outputchunk) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/OutputChunk.php#L18)

<a id="libtmux-outputchunk-construct"></a>

### `LibTmux\OutputChunk::__construct`

```php
public function __construct(public PaneId $paneId, public string $bytes)
```

Created by the library. Read chunks with [`OutputSubscription::next()`](#libtmux-outputsubscription-next).

```php
/**
 * @param PaneId $paneId The pane that wrote the output.
 * @param string $bytes The output as raw bytes. A line can continue in the next chunk of the same pane.
 */
```

[Declaring type](#libtmux-outputchunk) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/OutputChunk.php#L18)

<a id="libtmux-outputsubscription"></a>

### `LibTmux\OutputSubscription`

```php
final class OutputSubscription
```

A bounded feed of output from the physical panes in one observed session.

Each subscriber queues up to 256 unread chunks and 1 MiB (1,048,576 bytes) of decoded
pane output. A chunk exceeding either allowance ends that subscriber and discards its queue.

Subscribers to the same session on one server handle share a control connection. Each wire
record may contain up to 1 MiB before its newline. The connection allows 8 MiB of pending
data. Each frozen pane ID and each queue entry costs 128 bytes, plus the ID bytes for membership.
The connection also counts incoming wire bytes and charges each shared chunk payload once.

All handles on one Revolt driver share 64 subscription slots and 32 MiB of pending data
with other operations. If a wire record or shared budget overflows during delivery, every
subscriber on the affected connection loses its queue. At admission, [`Server::watchOutput()`](#libtmux-server-watchoutput)
throws [`\LibTmux\Exception\OutputLimitExceeded`](#libtmux-exception-outputlimitexceeded) if a slot or frozen membership cannot fit.

[Source](../src/OutputSubscription.php#L38)

<a id="libtmux-outputsubscription-destruct"></a>

### `LibTmux\OutputSubscription::__destruct`

```php
public function __destruct()
```

End the subscription if it is still open.

[Declaring type](#libtmux-outputsubscription) · [Source](../src/OutputSubscription.php#L216)

<a id="libtmux-outputsubscription-close"></a>

### `LibTmux\OutputSubscription::close`

```php
public function close(): void
```

Detach the observer after the last subscriber closes.

[Declaring type](#libtmux-outputsubscription) · [Source](../src/OutputSubscription.php#L208)

<a id="libtmux-outputsubscription-next"></a>

### `LibTmux\OutputSubscription::next`

```php
public function next(Deadline $deadline, ?callable $cancelled = null): ?OutputChunk
```

Wait for the next pane fragment. A clean close wakes its reader and returns null.

A terminal loss discards buffered output. See [subscription limits](#libtmux-outputsubscription) and
[loss reasons and recovery](#libtmux-exception-outputlost-property-reason). tmux can also omit output silently,
so dashboards should periodically redraw from a fresh pane capture.

Throws [`TimedOut`](#libtmux-exception-timedout). The caller’s deadline expired. The subscription remains available.

Throws [`Cancelled`](#libtmux-exception-cancelled). The caller cancelled this read.

Throws [`LogicException`](https://www.php.net/class.logicexception). Another reader is pending on this subscription.

Throws [`OutputLost`](#libtmux-exception-outputlost). Capture the pane's current screen and subscribe from a fresh session observation.

```php
/**
 * @param Deadline $deadline When to stop waiting. The subscription stays open.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 */
```

[Declaring type](#libtmux-outputsubscription) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\OutputChunk`](#libtmux-outputchunk) · [Source](../src/OutputSubscription.php#L124)

<a id="libtmux-panetarget"></a>

### `LibTmux\PaneTarget`

```php
final readonly class PaneTarget
```

A pane selected for an explicit operation on a server.

[Source](../src/PaneTarget.php#L23)

<a id="libtmux-panetarget-property-id"></a>

### `LibTmux\PaneTarget::$id`

```php
public PaneId $id
```

The ID of the pane.

[Declaring type](#libtmux-panetarget) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [Source](../src/PaneTarget.php#L26)

<a id="libtmux-panetarget-property-target"></a>

### `LibTmux\PaneTarget::$target`

```php
public PaneId|PaneRef $target
```

The ID or observed reference that selects the pane. A reference is checked before each operation.

[Declaring type](#libtmux-panetarget) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [`LibTmux\Model\PaneRef`](#libtmux-model-paneref) · [Source](../src/PaneTarget.php#L36)

<a id="libtmux-panetarget-capture"></a>

### `LibTmux\PaneTarget::capture`

```php
public function capture(bool $joinWrapped = false, ?Deadline $deadline = null, ?callable $cancelled = null): string
```

Read the visible pane screen as bytes. Set joinWrapped to join physical rows wrapped by tmux.

Throws [`\LibTmux\Exception\TargetGone`](#libtmux-exception-targetgone). Select a surviving pane in a fresh snapshot.

Throws [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). Take a new snapshot on the handle and select the intended pane again.

Throws [`\LibTmux\Exception\UnverifiableTarget`](#libtmux-exception-unverifiabletarget). Open the actual socket in a trusted directory and observe the pane there.

Example [`examples/recover-reference.php`](../examples/recover-reference.php).

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Check the endpoint and dispatch state when the target cannot be verified.

See [`capture-pane`](https://libtmux.org/tmux/latest/manual/capture-pane/).

Example [`examples/split-and-capture.php`](../examples/split-and-capture.php).

```php
/**
 * @param bool $joinWrapped Join the rows that tmux wrapped into one line.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-panetarget) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PaneTarget.php#L59)

<a id="libtmux-panetarget-sendkeys"></a>

### `LibTmux\PaneTarget::sendKeys`

```php
public function sendKeys(Key|array $keys, ?Deadline $deadline = null, ?callable $cancelled = null): void
```

Send one named key or a nonempty sequence in order.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The list of keys is empty.

Throws [`PaneDied`](#libtmux-exception-panedied). The pane belongs to a retained program that has exited.

Throws [`\LibTmux\Exception\TargetGone`](#libtmux-exception-targetgone). Select a surviving pane in a fresh snapshot.

Throws [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). Take a new snapshot on the handle and select the intended pane again.

Throws [`\LibTmux\Exception\UnverifiableTarget`](#libtmux-exception-unverifiabletarget). Open the actual socket in a trusted directory and observe the pane there.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect [`TransportFailure::$dispatch`](#libtmux-exception-transportfailure-property-dispatch) before sending again. The pane may already have the input.

See [`send-keys`](https://libtmux.org/tmux/latest/manual/send-keys/).

```php
/**
 * @param Key|array<array-key, Key> $keys One key, or several in the order to press them.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-panetarget) · [`LibTmux\Transport\Key`](#libtmux-transport-key) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PaneTarget.php#L110)

<a id="libtmux-panetarget-sendtext"></a>

### `LibTmux\PaneTarget::sendText`

```php
public function sendText(string $bytes, ?Deadline $deadline = null, ?callable $cancelled = null): void
```

Send up to 1024 literal bytes as hexadecimal key values. An empty string sends nothing.

Throws [`LengthException`](https://www.php.net/class.lengthexception). The text is longer than 1024 bytes. Send it in parts.

Throws [`PaneDied`](#libtmux-exception-panedied). The pane belongs to a retained program that has exited.

Throws [`\LibTmux\Exception\TargetGone`](#libtmux-exception-targetgone). Select a surviving pane in a fresh snapshot.

Throws [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). Take a new snapshot on the handle and select the intended pane again.

Throws [`\LibTmux\Exception\UnverifiableTarget`](#libtmux-exception-unverifiabletarget). Open the actual socket in a trusted directory and observe the pane there.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect [`TransportFailure::$dispatch`](#libtmux-exception-transportfailure-property-dispatch) before sending again. The pane may already have the input.

See [`send-keys`](https://libtmux.org/tmux/latest/manual/send-keys/).

```php
/**
 * @param string $bytes The text to type.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-panetarget) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PaneTarget.php#L81)

<a id="libtmux-panetarget-splithorizontal"></a>

### `LibTmux\PaneTarget::splitHorizontal`

```php
public function splitHorizontal(Program|ShellCommand|null $program = null, ?int $percent = null, ?Deadline $deadline = null, ?callable $cancelled = null): self
```

Split the pane side by side and return the new pane target. Supply a percentage from 1 through 99.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The percentage is not from 1 to 99.

Throws [`LengthException`](https://www.php.net/class.lengthexception). The program is too long for one tmux command, at about 3,300 bytes of executable and arguments. Nothing was created.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). If dispatch started and the reply lacks a pane ID, inspect the server before repeating the split.

See [`split-window`](https://libtmux.org/tmux/latest/manual/split-window/).

Example [`examples/split-and-capture.php`](../examples/split-and-capture.php).

```php
/**
 * @param Program|ShellCommand|null $program What the new pane runs. Null starts the default shell.
 * @param ?int $percent The width of the new pane, from 1 to 99 percent. Null lets tmux decide.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-panetarget) · [`LibTmux\Transport\Program`](#libtmux-transport-program) · [`LibTmux\Transport\ShellCommand`](#libtmux-transport-shellcommand) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\PaneTarget`](#libtmux-panetarget) · [Source](../src/PaneTarget.php#L134)

<a id="libtmux-panetarget-waitfortext"></a>

### `LibTmux\PaneTarget::waitForText`

```php
public function waitForText(string $text, Deadline $deadline, ?callable $cancelled = null): string
```

Poll the visible screen for a nonempty byte substring and return the matching joined screen. Echoed input also appears on that screen.

Throws [`PaneDied`](#libtmux-exception-panedied). A retained pane exited before a match. Inspect its final screen with [`self::capture()`](#libtmux-panetarget-capture).

Throws [`\LibTmux\Exception\TimedOut`](#libtmux-exception-timedout). The deadline expired before a match. Inspect the screen or retry with a new deadline.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). tmux did not answer, or the pane can no longer be read.

See [`self::capture()`](#libtmux-panetarget-capture).

Example [`examples/split-and-capture.php`](../examples/split-and-capture.php).

```php
/**
 * @param string $text The bytes to look for. An empty string throws `InvalidArgumentException`.
 * @param Deadline $deadline When to stop waiting.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-panetarget) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PaneTarget.php#L163)

<a id="libtmux-programjob"></a>

### `LibTmux\ProgramJob`

```php
final readonly class ProgramJob
```

A running or completed program on the terminal allocated for this execution.
Sending input after the program exits throws [`\LibTmux\Exception\PaneDied`](#libtmux-exception-panedied). Read its result with [`self::wait()`](#libtmux-programjob-wait).

From tmux 3.8 another client can empty the pane with `respawn-pane -E` and put its own text there. Input,
[`self::wait()`](#libtmux-programjob-wait) and [`self::close()`](#libtmux-programjob-close) then throw [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). On tmux 3.8 itself,
reading the pane returns that text, and an `after-display-message` hook that runs `display-message -I` against a non-empty
pane can mask an emptied pane because tmux emits the same error text. tmux 3.8b clears `pane_tty` on an emptied pane and
refuses it before running `display-message -I`.

[Source](../src/ProgramJob.php#L20)

<a id="libtmux-programjob-property-pane"></a>

### `LibTmux\ProgramJob::$pane`

```php
public PaneTarget $pane
```

The pane that runs the program. Use it to send input or read the screen.

[Declaring type](#libtmux-programjob) · [`LibTmux\PaneTarget`](#libtmux-panetarget) · [Source](../src/ProgramJob.php#L26)

<a id="libtmux-programjob-close"></a>

### `LibTmux\ProgramJob::close`

```php
public function close(): void
```

Remove this job's private session when its terminal and topology still match, and end its program.
tmux hangs up the terminal of a program that is still running. A program that still runs half a second later gets
`SIGTERM`, and `SIGKILL` one second after that. Processes the program started are left alone. So is a program that
ignores the hang-up and has moved to another controlling terminal, because the job can then no longer tell that it is
the program.

Output that another client's `pipe-pane` command has not taken yet is lost with the pane. [`self::wait()`](#libtmux-programjob-wait) waits
for that command, and a close does not.

On tmux 3.7 through 3.7c, a close first lets the command end that another fiber is running for this job, because ending
it could end the daemon. If a hook of another client holds that command for more than two seconds, the close throws
[`\LibTmux\Exception\TimedOut`](#libtmux-exception-timedout). The other fiber then goes on until the hook ends or its own deadline passes.

A job whose pane is already gone, or whose daemon no longer listens on its socket, closes without an error and
still ends the program. So does a second close.

Throws [`\LibTmux\Exception\TimedOut`](#libtmux-exception-timedout). An outstanding operation still holds the terminal, or tmux did not answer in time. Nothing is released. Close again.

Throws [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). Another client changed the job's pane, window or session, or the socket changed. Nothing is removed, a running program keeps running, and every later close throws it again. To end the program, close the server, which also stops its daemon and every other session on it.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). tmux did not remove the session, or the program outlived `SIGKILL`. Nothing is released. Close again, or close the server.

Throws [`RuntimeException`](https://www.php.net/class.runtimeexception). The session and the program are gone, and a private launch file could not be removed. Every later close throws it again.

[Declaring type](#libtmux-programjob) · [Source](../src/ProgramJob.php#L87)

<a id="libtmux-programjob-wait"></a>

### `LibTmux\ProgramJob::wait`

```php
public function wait(Deadline $deadline, ?callable $cancelled = null): ProgramResult
```

Wait for this program's final screen and status. Once the screen is final, repeated calls return the same result.

On every tmux release that runs a program here, 3.7 through 3.8b, the screen can lack the end of the output of a program that exits
right after writing it. The exit code and signal are exact. tmux
[looks for unread output](https://github.com/tmux/tmux/blob/3.7/window.c#L372-L384) before it marks the pane of a program
it has collected dead, and the end can still be missing. While another client in control mode does not read its output, tmux
stops reading the pane, and what the program writes from then on can be missing too. `clipped` reports neither.

tmux can also hold the pane open after the program has gone, when output was unread at the exit. By then it has
[recorded the program's status](https://github.com/tmux/tmux/blob/3.8/server.c#L498-L503). The wait returns that status,
and the screen once it stops changing. A process that the program left behind can keep writing there. If the screen still
changes after one second, the wait returns the status with the screen of that moment.

Another client can let `pipe-pane` copy the output to a command, such as a log. tmux keeps the pane open until that
command has taken all of it, and the wait lasts as long.

A status that the wait has seen is not lost to the deadline. Shortly before it, the wait returns the status with the
screen as last read, although the screen still changes or the command of a pipe is not done. `clipped` is true if the
screen was not final, and the lines are empty if there was no time to read any. Wait again for the rest.

Throws [`\LibTmux\Exception\Cancelled`](#libtmux-exception-cancelled). This wait was cancelled. Another waiter can still collect the result.

Throws [`\LibTmux\Exception\TimedOut`](#libtmux-exception-timedout). tmux had not reported the end of the program. Wait again with a new deadline.

Throws [`\LibTmux\Exception\ProgramClosed`](#libtmux-exception-programclosed). The job closed before its result was collected.

Throws [`\LibTmux\Exception\ProgramStatusUnavailable`](#libtmux-exception-programstatusunavailable). tmux could not attribute a status to this execution.

Throws [`\LibTmux\Exception\StaleReference`](#libtmux-exception-stalereference). Another client gave this pane another program, or emptied it. Take a fresh snapshot to inspect it.

Throws [`\LibTmux\Exception\TargetGone`](#libtmux-exception-targetgone). The job's pane was removed, and its status with it. Close the job.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). tmux did not answer, or its daemon has stopped and the status went with it. Close the job.

```php
/**
 * @param Deadline $deadline When to stop waiting. The program keeps running.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-programjob) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\ProgramResult`](#libtmux-programresult) · [Source](../src/ProgramJob.php#L60)

<a id="libtmux-programresult"></a>

### `LibTmux\ProgramResult`

```php
final readonly class ProgramResult
```

The final rendered terminal and status of one released launch attempt.

The capture includes up to 200 physical history rows and 1 MiB of the newest terminal rows. An oversized row is omitted.
When the 1 MiB bound trims the front of the capture, the partial first line is dropped so the cut never splits a UTF-8 code
point. Text comes from tmux's rendered screen: carriage returns overwrite from column 0 instead of appearing in the string,
wide and combining cells stay as UTF-8 bytes, and invalid UTF-8 bytes appear as tmux's replacement character (`U+FFFD`).
Clearing or evicting history can remove the beginning of a wrapped line. An unverified first line stays out of [`self::completeLines()`](#libtmux-programresult-completelines).

On tmux without history counters, the launcher can place one styled blank cell in a pristine pane's scrollback.
The native history gains one row and can reach its limit one row earlier. The public capture and its budgets exclude that row.
A small or disabled history, disabled scroll-on-clear, owner staging hooks, or a missing mark can leave the first line unverified.

tmux deletes rows below the cursor when a window gets lower, and counts nothing. [`self::$clipped`](#libtmux-programresult-property-clipped) is therefore true once
a read of the program's status has seen the window get lower. A window that gets lower and higher again between two reads,
or while nothing waits for the program, can lose rows unnoticed.

tmux can restore the main screen when a program exits the alternate screen. A visit to the alternate screen in the middle of
a wrapped line makes [`self::completeLines()`](#libtmux-programresult-completelines) return the parts before and after it as two lines.
Exit codes 126 and 127 can come from the launcher or the program. The status alone cannot identify which ran.

[Source](../src/ProgramResult.php#L30)

<a id="libtmux-programresult-property-clipped"></a>

### `LibTmux\ProgramResult::$clipped`

```php
public bool $clipped
```

Whether rows that the terminal showed are missing or may be missing.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L47)

<a id="libtmux-programresult-property-exitcode"></a>

### `LibTmux\ProgramResult::$exitCode`

```php
public ?int $exitCode
```

The exit code, or null when a signal ended the program.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L43)

<a id="libtmux-programresult-property-firstlinecomplete"></a>

### `LibTmux\ProgramResult::$firstLineComplete`

```php
public bool $firstLineComplete
```

Whether the first captured line is known to start where the program started it. A lower window can still have cut its end.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L48)

<a id="libtmux-programresult-property-history"></a>

### `LibTmux\ProgramResult::$history`

```php
public array $history
```

Logical rows above the viewport. A row can continue into the viewport.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L46)

<a id="libtmux-programresult-property-lastlinecomplete"></a>

### `LibTmux\ProgramResult::$lastLineComplete`

```php
public bool $lastLineComplete
```

Whether the last captured line ends with a line break.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L49)

<a id="libtmux-programresult-property-terminationsignal"></a>

### `LibTmux\ProgramResult::$terminationSignal`

```php
public ?int $terminationSignal
```

The number of the signal that ended the program, or null when it exited.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L44)

<a id="libtmux-programresult-property-visiblescreen"></a>

### `LibTmux\ProgramResult::$visibleScreen`

```php
public string $visibleScreen
```

The text of the final screen. Wrapped rows are joined and trailing spaces are kept.

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L45)

<a id="libtmux-programresult-completelines"></a>

### `LibTmux\ProgramResult::completeLines`

```php
public function completeLines(): array
```

Read complete rendered rows with native soft wraps joined across the viewport boundary.
The last row is left out while tmux marks it as wrapped, as it does once a text was too long for that row.

Once the window got lower, a wrapped line can lack its end, or go on with what the program wrote later. Nothing marks
such a line. [`self::$clipped`](#libtmux-programresult-property-clipped) is true only if a read of the program's status saw the lower window.

```php
/**
 * @return list<string>
 */
```

[Declaring type](#libtmux-programresult) · [Source](../src/ProgramResult.php#L66)

<a id="libtmux-query-boolfield"></a>

### `LibTmux\Query\BoolField`

```php
final readonly class BoolField extends Field
```

A field that is true or false.

```php
/**
 * @template T of Observation
 * @extends Field<T>
 */
```

[`LibTmux\Query\Field`](#libtmux-query-field) · [Source](../src/Query/BoolField.php#L15)

<a id="libtmux-query-boolfield-eq"></a>

### `LibTmux\Query\BoolField::eq`

```php
public function eq(bool $value): Filter
```

Match when the field has this value.

```php
/**
 * @param bool $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-boolfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/BoolField.php#L23)

<a id="libtmux-query-boolfield-in"></a>

### `LibTmux\Query\BoolField::in`

```php
public function in(bool ...$values): Filter
```

Match when the field has one of these values. With no values, nothing matches.

```php
/**
 * @param bool ...$values The values to accept.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-boolfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/BoolField.php#L34)

<a id="libtmux-query-clientfields"></a>

### `LibTmux\Query\ClientFields`

```php
final class ClientFields
```

The fields of a client that a filter can compare.

[Source](../src/Query/ClientFields.php#L13)

<a id="libtmux-query-clientfields-created"></a>

### `LibTmux\Query\ClientFields::created`

```php
public static function created(): IntField
```

Compare the tmux format `client_created`.

```php
/**
 * @return IntField<Client>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-client-created) · [Source](../src/Query/ClientFields.php#L50)

<a id="libtmux-query-clientfields-name"></a>

### `LibTmux\Query\ClientFields::name`

```php
public static function name(): TextField
```

Compare the tmux format `client_name`.

```php
/**
 * @return TextField<Client>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-client-name) · [Source](../src/Query/ClientFields.php#L20)

<a id="libtmux-query-clientfields-pid"></a>

### `LibTmux\Query\ClientFields::pid`

```php
public static function pid(): IntField
```

Compare the tmux format `client_pid`.

```php
/**
 * @return IntField<Client>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-client-pid) · [Source](../src/Query/ClientFields.php#L40)

<a id="libtmux-query-clientfields-session"></a>

### `LibTmux\Query\ClientFields::session`

```php
public static function session(): OneField
```

Test the client's session with a filter for sessions.

```php
/**
 * @return OneField<Client, Session>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\OneField`](#libtmux-query-onefield) · [Observation field](fields.md#field-client-session) · [Source](../src/Query/ClientFields.php#L70)

<a id="libtmux-query-clientfields-sessionid"></a>

### `LibTmux\Query\ClientFields::sessionId`

```php
public static function sessionId(): OptionalIdField
```

Compare the tmux format `session_id`, which can be empty.

```php
/**
 * @return OptionalIdField<Client, SessionId>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\OptionalIdField`](#libtmux-query-optionalidfield) · [Observation field](fields.md#field-client-sessionid) · [Source](../src/Query/ClientFields.php#L60)

<a id="libtmux-query-clientfields-tty"></a>

### `LibTmux\Query\ClientFields::tty`

```php
public static function tty(): TextField
```

Compare the tmux format `client_tty`.

```php
/**
 * @return TextField<Client>
 */
```

[Declaring type](#libtmux-query-clientfields) · [`LibTmux\Query\ClientFields`](#libtmux-query-clientfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-client-tty) · [Source](../src/Query/ClientFields.php#L30)

<a id="libtmux-query-field"></a>

### `LibTmux\Query\Field`

```php
abstract readonly class Field
```

The base of the fields that a filter compares.

```php
/**
 * @template T of Observation
 */
```

[Source](../src/Query/Field.php#L14)

<a id="libtmux-query-field-construct"></a>

### `LibTmux\Query\Field::__construct`

```php
public function __construct(protected string $model, protected string $token)
```

Created by the field catalogues, such as [`PaneFields`](#libtmux-query-panefields).

```php
/**
 * @param class-string<T> $model
 */
```

[Declaring type](#libtmux-query-field) · [Source](../src/Query/Field.php#L21)

<a id="libtmux-query-filter"></a>

### `LibTmux\Query\Filter`

```php
final readonly class Filter
```

A reusable condition on one kind of snapshot object. Combine conditions with [`self::and()`](#libtmux-query-filter-and), [`self::or()`](#libtmux-query-filter-or) and
[`self::not()`](#libtmux-query-filter-not), then select with [`Selection::matching()`](#libtmux-query-selection-matching).

```php
/**
 * @template T of object
 */
```

[Source](../src/Query/Filter.php#L17)

<a id="libtmux-query-filter-property-expression"></a>

### `LibTmux\Query\Filter::$expression`

```php
public Expression $expression
```

The condition that [`self::matches()`](#libtmux-query-filter-matches) evaluates and [`FilterCodec`](#libtmux-query-filtercodec) saves.

[Declaring type](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L24)

<a id="libtmux-query-filter-property-model"></a>

### `LibTmux\Query\Filter::$model`

```php
public string $model
```

The class of the objects that the filter tests.

[Declaring type](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L24)

<a id="libtmux-query-filter-allof"></a>

### `LibTmux\Query\Filter::allOf`

```php
public static function allOf(string $model, self ...$filters): self
```

Match when every filter matches. With no filters, every object of the model matches.

```php
/**
 * @template M of Observation
 * @param class-string<M> $model The class that the filters compare.
 * @param Filter<M> ...$filters The filters that must all match.
 * @return Filter<M>
 */
```

[Declaring type](#libtmux-query-filter) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L39)

<a id="libtmux-query-filter-and"></a>

### `LibTmux\Query\Filter::and`

```php
public function and(self ...$others): self
```

Match when this filter and all the others match.

```php
/**
 * @param self<T> ...$others The filters that must match too.
 * @return self<T>
 */
```

[Declaring type](#libtmux-query-filter) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L67)

<a id="libtmux-query-filter-anyof"></a>

### `LibTmux\Query\Filter::anyOf`

```php
public static function anyOf(string $model, self ...$filters): self
```

Match when at least one filter matches. With no filters, nothing matches.

```php
/**
 * @template M of Observation
 * @param class-string<M> $model The class that the filters compare.
 * @param Filter<M> ...$filters The filters of which one must match.
 * @return Filter<M>
 */
```

[Declaring type](#libtmux-query-filter) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L54)

<a id="libtmux-query-filter-matches"></a>

### `LibTmux\Query\Filter::matches`

```php
public function matches(object $row): bool
```

Return whether the object matches. An object of another class throws `InvalidArgumentException`.

```php
/**
 * @param T $row An object from a snapshot.
 */
```

[Declaring type](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L112)

<a id="libtmux-query-filter-not"></a>

### `LibTmux\Query\Filter::not`

```php
public function not(): self
```

Match the objects that this filter rejects.

```php
/**
 * @return self<T>
 */
```

[Declaring type](#libtmux-query-filter) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L88)

<a id="libtmux-query-filter-or"></a>

### `LibTmux\Query\Filter::or`

```php
public function or(self ...$others): self
```

Match when this filter or any of the others matches.

```php
/**
 * @param self<T> ...$others The filters that can match instead.
 * @return self<T>
 */
```

[Declaring type](#libtmux-query-filter) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/Filter.php#L78)

<a id="libtmux-query-filtercodec"></a>

### `LibTmux\Query\FilterCodec`

```php
final class FilterCodec
```

Convert a filter to and from the JSON that a [`WireProfile`](#libtmux-query-wireprofile) defines.

[Source](../src/Query/FilterCodec.php#L21)

<a id="libtmux-query-filtercodec-fields"></a>

### `LibTmux\Query\FilterCodec::FIELDS`

```php
public const array FIELDS = [
        Pane::class => ['pane_id', 'pane_width', 'pane_height', 'pane_active', 'pane_dead', 'pane_title', 'pane_current_command', 'pane_left', 'pane_top'],
        Session::class => ['session_id', 'session_name', 'session_windows'],
        Window::class => ['window_id', 'window_name', 'window_width', 'window_height', 'window_panes'],
        Client::class => ['client_name', 'client_tty', 'client_pid'],
    ]
```

The tmux formats that a [`WireProfile::RustV1`](#libtmux-query-wireprofile-rustv1) document can compare, by model.

[Declaring type](#libtmux-query-filtercodec) · [`LibTmux\Model\Pane`](#libtmux-model-pane) · [`LibTmux\Model\Session`](#libtmux-model-session) · [`LibTmux\Model\Window`](#libtmux-model-window) · [`LibTmux\Model\Client`](#libtmux-model-client) · [Source](../src/Query/FilterCodec.php#L26)

<a id="libtmux-query-filtercodec-targets"></a>

### `LibTmux\Query\FilterCodec::TARGETS`

```php
public const array TARGETS = [Pane::class => 'pane', Session::class => 'session', Window::class => 'window', Client::class => 'client']
```

Native Rust snapshot targets have scalar descriptors. Linked rows and graph relations use different peer types.

[Declaring type](#libtmux-query-filtercodec) · [`LibTmux\Model\Pane`](#libtmux-model-pane) · [`LibTmux\Model\Session`](#libtmux-model-session) · [`LibTmux\Model\Window`](#libtmux-model-window) · [`LibTmux\Model\Client`](#libtmux-model-client) · [Source](../src/Query/FilterCodec.php#L24)

<a id="libtmux-query-filtercodec-decode"></a>

### `LibTmux\Query\FilterCodec::decode`

```php
public static function decode(string $model, array|string $document, WireProfile $profile = WireProfile::RustV1): Filter
```

Reload a saved filter for its declared observation model and wire profile. Malformed documents raise an invalid-argument exception.

Throws [`UnrepresentableFilter`](#libtmux-exception-unrepresentablefilter). The selected profile cannot represent the field, operand or expression.

Example [`examples/filter-exchange.php`](../examples/filter-exchange.php).

```php
/**
 * @template T of Observation
 * @param class-string<T> $model The class that the filter compares.
 * @param array<array-key, mixed>|string $document The JSON text, or the array decoded from it.
 * @param WireProfile $profile The format of the document.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-filtercodec) · [`LibTmux\Query\FilterCodec`](#libtmux-query-filtercodec) · [`LibTmux\Query\WireProfile`](#libtmux-query-wireprofile) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/FilterCodec.php#L48)

<a id="libtmux-query-filtercodec-encode"></a>

### `LibTmux\Query\FilterCodec::encode`

```php
public static function encode(Filter $filter, WireProfile $profile = WireProfile::RustV1): string
```

Save a filter as JSON in the selected wire profile. Use the same profile when reloading it.

Throws [`UnrepresentableFilter`](#libtmux-exception-unrepresentablefilter). Choose supported field predicates or evaluate the original filter locally.

See [`self::decode()`](#libtmux-query-filtercodec-decode).

Example [`examples/filter-exchange.php`](../examples/filter-exchange.php).

```php
/**
 * @template T of object
 * @param Filter<T> $filter The filter to save.
 * @param WireProfile $profile The format to write.
 */
```

[Declaring type](#libtmux-query-filtercodec) · [`LibTmux\Query\FilterCodec`](#libtmux-query-filtercodec) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [`LibTmux\Query\WireProfile`](#libtmux-query-wireprofile) · [Source](../src/Query/FilterCodec.php#L120)

<a id="libtmux-query-filtercodec-toarray"></a>

### `LibTmux\Query\FilterCodec::toArray`

```php
public static function toArray(Filter $filter, WireProfile $profile = WireProfile::RustV1): array
```

Build the checked wire document for the chosen profile.

Throws [`UnrepresentableFilter`](#libtmux-exception-unrepresentablefilter). Evaluate the predicate locally or choose a supported form.

See [`self::encode()`](#libtmux-query-filtercodec-encode).

```php
/**
 * @template T of object
 * @param Filter<T> $filter The filter to save.
 * @param WireProfile $profile The format to write.
 * @return array<string, mixed>
 */
```

[Declaring type](#libtmux-query-filtercodec) · [`LibTmux\Query\FilterCodec`](#libtmux-query-filtercodec) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [`LibTmux\Query\WireProfile`](#libtmux-query-wireprofile) · [Source](../src/Query/FilterCodec.php#L90)

<a id="libtmux-query-idfield"></a>

### `LibTmux\Query\IdField`

```php
readonly class IdField extends Field
```

A field that holds a tmux ID.

```php
/**
 * @template T of Observation
 * @template I of Id
 * @extends Field<T>
 */
```

[`LibTmux\Query\Field`](#libtmux-query-field) · [Source](../src/Query/IdField.php#L18)

<a id="libtmux-query-idfield-construct"></a>

### `LibTmux\Query\IdField::__construct`

```php
public function __construct(string $model, string $token, private string $idType)
```

Created by the field catalogues, such as [`PaneFields`](#libtmux-query-panefields).

```php
/**
 * @param class-string<T> $model
 * @param class-string<I> $idType
 */
```

[Declaring type](#libtmux-query-idfield) · [Source](../src/Query/IdField.php#L26)

<a id="libtmux-query-idfield-eq"></a>

### `LibTmux\Query\IdField::eq`

```php
public function eq(Id $id): Filter
```

Match when the field holds this ID. An ID of another kind throws `InvalidArgumentException`.

```php
/**
 * @param I $id The ID to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-idfield) · [`LibTmux\Model\Id`](#libtmux-model-id) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IdField.php#L37)

<a id="libtmux-query-idfield-in"></a>

### `LibTmux\Query\IdField::in`

```php
public function in(Id ...$ids): Filter
```

Match when the field holds one of these IDs. With no IDs, nothing matches.
An ID of another kind throws `InvalidArgumentException`.

```php
/**
 * @param I ...$ids The IDs to accept.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-idfield) · [`LibTmux\Model\Id`](#libtmux-model-id) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IdField.php#L49)

<a id="libtmux-query-intfield"></a>

### `LibTmux\Query\IntField`

```php
readonly class IntField extends Field
```

A field that holds a whole number.

```php
/**
 * @template T of Observation
 * @extends Field<T>
 */
```

[`LibTmux\Query\Field`](#libtmux-query-field) · [Source](../src/Query/IntField.php#L15)

<a id="libtmux-query-intfield-between"></a>

### `LibTmux\Query\IntField::between`

```php
public function between(int $lower, int $upper): Filter
```

Match the inclusive lower and upper bounds. Rust V1 saves the two comparisons in a conjunction.

```php
/**
 * @param int $lower The smallest value to accept.
 * @param int $upper The largest value to accept.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L90)

<a id="libtmux-query-intfield-eq"></a>

### `LibTmux\Query\IntField::eq`

```php
public function eq(int $value): Filter
```

Match when the number is equal to this value.

```php
/**
 * @param int $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L23)

<a id="libtmux-query-intfield-gt"></a>

### `LibTmux\Query\IntField::gt`

```php
public function gt(int $value): Filter
```

Match when the number is greater than this value.

```php
/**
 * @param int $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L45)

<a id="libtmux-query-intfield-gte"></a>

### `LibTmux\Query\IntField::gte`

```php
public function gte(int $value): Filter
```

Match when the number is greater than or equal to this value.

```php
/**
 * @param int $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L56)

<a id="libtmux-query-intfield-in"></a>

### `LibTmux\Query\IntField::in`

```php
public function in(int ...$values): Filter
```

Match when the number is one of these values. With no values, nothing matches.

```php
/**
 * @param int ...$values The values to accept.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L34)

<a id="libtmux-query-intfield-lt"></a>

### `LibTmux\Query\IntField::lt`

```php
public function lt(int $value): Filter
```

Match when the number is less than this value.

```php
/**
 * @param int $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L67)

<a id="libtmux-query-intfield-lte"></a>

### `LibTmux\Query\IntField::lte`

```php
public function lte(int $value): Filter
```

Match when the number is less than or equal to this value.

```php
/**
 * @param int $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-intfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/IntField.php#L78)

<a id="libtmux-query-manyfield"></a>

### `LibTmux\Query\ManyField`

```php
final readonly class ManyField
```

A relation to several objects, such as the panes of a window. Test whether any, all or none of them match a filter.

```php
/**
 * @template T of Observation
 * @template C of Observation
 */
```

[Source](../src/Query/ManyField.php#L15)

<a id="libtmux-query-manyfield-property-related"></a>

### `LibTmux\Query\ManyField::$related`

```php
public string $related
```

The class of the related objects, which the filter must be for.

[Declaring type](#libtmux-query-manyfield) · [Source](../src/Query/ManyField.php#L23)

<a id="libtmux-query-manyfield-construct"></a>

### `LibTmux\Query\ManyField::__construct`

```php
public function __construct(private string $model, private string $token, public string $related)
```

Created by the field catalogues, such as [`PaneFields`](#libtmux-query-panefields).

```php
/**
 * @param class-string<T> $model
 * @param class-string<C> $related The class of the related objects, which the filter must be for.
 */
```

[Declaring type](#libtmux-query-manyfield) · [Source](../src/Query/ManyField.php#L23)

<a id="libtmux-query-manyfield-all"></a>

### `LibTmux\Query\ManyField::all`

```php
public function all(Filter $predicate): Filter
```

Match when every related object matches the filter. It also matches when there are none.

```php
/**
 * @param Filter<C> $predicate The filter for the related objects.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-manyfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/ManyField.php#L42)

<a id="libtmux-query-manyfield-any"></a>

### `LibTmux\Query\ManyField::any`

```php
public function any(Filter $predicate): Filter
```

Match when at least one related object matches the filter.

```php
/**
 * @param Filter<C> $predicate The filter for the related objects.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-manyfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/ManyField.php#L31)

<a id="libtmux-query-manyfield-none"></a>

### `LibTmux\Query\ManyField::none`

```php
public function none(Filter $predicate): Filter
```

Match when no related object matches the filter. It also matches when there are none.

```php
/**
 * @param Filter<C> $predicate The filter for the related objects.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-manyfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/ManyField.php#L53)

<a id="libtmux-query-onefield"></a>

### `LibTmux\Query\OneField`

```php
final readonly class OneField
```

A relation to one object, such as the window of a pane. Test whether it matches a filter.

```php
/**
 * @template T of Observation
 * @template C of Observation
 */
```

[Source](../src/Query/OneField.php#L15)

<a id="libtmux-query-onefield-property-related"></a>

### `LibTmux\Query\OneField::$related`

```php
public string $related
```

The class of the related object, which the filter must be for.

[Declaring type](#libtmux-query-onefield) · [Source](../src/Query/OneField.php#L23)

<a id="libtmux-query-onefield-construct"></a>

### `LibTmux\Query\OneField::__construct`

```php
public function __construct(private string $model, private string $token, public string $related)
```

Created by the field catalogues, such as [`PaneFields`](#libtmux-query-panefields).

```php
/**
 * @param class-string<T> $model
 * @param class-string<C> $related The class of the related object, which the filter must be for.
 */
```

[Declaring type](#libtmux-query-onefield) · [Source](../src/Query/OneField.php#L23)

<a id="libtmux-query-onefield-is"></a>

### `LibTmux\Query\OneField::is`

```php
public function is(Filter $predicate): Filter
```

Match when the related object matches the filter. An absent object never matches.

```php
/**
 * @param Filter<C> $predicate The filter for the related object.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-onefield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/OneField.php#L31)

<a id="libtmux-query-onefield-isnot"></a>

### `LibTmux\Query\OneField::isNot`

```php
public function isNot(Filter $predicate): Filter
```

Match when the related object does not match the filter, or is absent.

```php
/**
 * @param Filter<C> $predicate The filter for the related object.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-onefield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/OneField.php#L42)

<a id="libtmux-query-optionalidfield"></a>

### `LibTmux\Query\OptionalIdField`

```php
final readonly class OptionalIdField extends IdField
```

A tmux ID that can be absent, such as the session of a client.

```php
/**
 * @template T of Observation
 * @template I of Id
 * @extends IdField<T, I>
 */
```

[`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Source](../src/Query/OptionalIdField.php#L17)

<a id="libtmux-query-optionalidfield-isnull"></a>

### `LibTmux\Query\OptionalIdField::isNull`

```php
public function isNull(): Filter
```

Match when tmux reported no ID. The other comparisons never match an absent ID.

```php
/**
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-optionalidfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/OptionalIdField.php#L24)

<a id="libtmux-query-optionalintfield"></a>

### `LibTmux\Query\OptionalIntField`

```php
final readonly class OptionalIntField extends IntField
```

A whole number that can be absent, such as the exit status of a pane.

```php
/**
 * @template T of Observation
 * @extends IntField<T>
 */
```

[`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Source](../src/Query/OptionalIntField.php#L15)

<a id="libtmux-query-optionalintfield-isnull"></a>

### `LibTmux\Query\OptionalIntField::isNull`

```php
public function isNull(): Filter
```

Match when tmux reported no number. The other comparisons never match an absent number.

```php
/**
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-optionalintfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/OptionalIntField.php#L22)

<a id="libtmux-query-panefields"></a>

### `LibTmux\Query\PaneFields`

```php
final class PaneFields
```

The fields of a pane that a filter can compare.

[Source](../src/Query/PaneFields.php#L14)

<a id="libtmux-query-panefields-active"></a>

### `LibTmux\Query\PaneFields::active`

```php
public static function active(): BoolField
```

Compare the tmux format `pane_active`.

```php
/**
 * @return BoolField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-pane-active) · [Source](../src/Query/PaneFields.php#L61)

<a id="libtmux-query-panefields-currentcommand"></a>

### `LibTmux\Query\PaneFields::currentCommand`

```php
public static function currentCommand(): TextField
```

Compare the tmux format `pane_current_command`.

```php
/**
 * @return TextField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-pane-currentcommand) · [Source](../src/Query/PaneFields.php#L81)

<a id="libtmux-query-panefields-dead"></a>

### `LibTmux\Query\PaneFields::dead`

```php
public static function dead(): BoolField
```

Compare the tmux format `pane_dead`.

```php
/**
 * @return BoolField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-pane-dead) · [Source](../src/Query/PaneFields.php#L91)

<a id="libtmux-query-panefields-exitstatus"></a>

### `LibTmux\Query\PaneFields::exitStatus`

```php
public static function exitStatus(): OptionalIntField
```

Compare the tmux format `pane_dead_status`, which can be empty.

```php
/**
 * @return OptionalIntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\OptionalIntField`](#libtmux-query-optionalintfield) · [Observation field](fields.md#field-pane-exitstatus) · [Source](../src/Query/PaneFields.php#L101)

<a id="libtmux-query-panefields-floating"></a>

### `LibTmux\Query\PaneFields::floating`

```php
public static function floating(): BoolField
```

Compare the tmux format `pane_floating_flag`. The library reads it on tmux 3.8 and later.

```php
/**
 * @return BoolField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-pane-floating) · [Source](../src/Query/PaneFields.php#L131)

<a id="libtmux-query-panefields-height"></a>

### `LibTmux\Query\PaneFields::height`

```php
public static function height(): IntField
```

Compare the tmux format `pane_height`.

```php
/**
 * @return IntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-pane-height) · [Source](../src/Query/PaneFields.php#L51)

<a id="libtmux-query-panefields-id"></a>

### `LibTmux\Query\PaneFields::id`

```php
public static function id(): IdField
```

Compare the tmux format `pane_id`.

```php
/**
 * @return IdField<Pane, PaneId>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-pane-id) · [Source](../src/Query/PaneFields.php#L21)

<a id="libtmux-query-panefields-left"></a>

### `LibTmux\Query\PaneFields::left`

```php
public static function left(): IntField
```

Compare the tmux format `pane_left`.

```php
/**
 * @return IntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-pane-left) · [Source](../src/Query/PaneFields.php#L111)

<a id="libtmux-query-panefields-modal"></a>

### `LibTmux\Query\PaneFields::modal`

```php
public static function modal(): BoolField
```

Compare the tmux format `pane_modal_flag`. The library reads it on tmux 3.8 and later.

```php
/**
 * @return BoolField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-pane-modal) · [Source](../src/Query/PaneFields.php#L141)

<a id="libtmux-query-panefields-placementkind"></a>

### `LibTmux\Query\PaneFields::placementKind`

```php
public static function placementKind(): PlacementField
```

Compare `placement_kind`, which the library derives from other tmux formats.

```php
/**
 * @return PlacementField
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\PlacementField`](#libtmux-query-placementfield) · [Observation field](fields.md#field-pane-placementkind) · [Source](../src/Query/PaneFields.php#L161)

<a id="libtmux-query-panefields-title"></a>

### `LibTmux\Query\PaneFields::title`

```php
public static function title(): TextField
```

Compare the tmux format `pane_title`.

```php
/**
 * @return TextField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-pane-title) · [Source](../src/Query/PaneFields.php#L71)

<a id="libtmux-query-panefields-top"></a>

### `LibTmux\Query\PaneFields::top`

```php
public static function top(): IntField
```

Compare the tmux format `pane_top`.

```php
/**
 * @return IntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-pane-top) · [Source](../src/Query/PaneFields.php#L121)

<a id="libtmux-query-panefields-width"></a>

### `LibTmux\Query\PaneFields::width`

```php
public static function width(): IntField
```

Compare the tmux format `pane_width`.

```php
/**
 * @return IntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-pane-width) · [Source](../src/Query/PaneFields.php#L41)

<a id="libtmux-query-panefields-window"></a>

### `LibTmux\Query\PaneFields::window`

```php
public static function window(): OneField
```

Test the pane's window with a filter for windows.

```php
/**
 * @return OneField<Pane, Window>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\OneField`](#libtmux-query-onefield) · [Observation field](fields.md#field-pane-window) · [Source](../src/Query/PaneFields.php#L171)

<a id="libtmux-query-panefields-windowid"></a>

### `LibTmux\Query\PaneFields::windowId`

```php
public static function windowId(): IdField
```

Compare the tmux format `window_id`.

```php
/**
 * @return IdField<Pane, WindowId>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-pane-windowid) · [Source](../src/Query/PaneFields.php#L31)

<a id="libtmux-query-panefields-z"></a>

### `LibTmux\Query\PaneFields::z`

```php
public static function z(): OptionalIntField
```

Compare the tmux format `pane_z`, which can be empty. The library reads it on tmux 3.8 and later.

```php
/**
 * @return OptionalIntField<Pane>
 */
```

[Declaring type](#libtmux-query-panefields) · [`LibTmux\Query\PaneFields`](#libtmux-query-panefields) · [`LibTmux\Query\OptionalIntField`](#libtmux-query-optionalintfield) · [Observation field](fields.md#field-pane-z) · [Source](../src/Query/PaneFields.php#L151)

<a id="libtmux-query-panequery"></a>

### `LibTmux\Query\PaneQuery`

```php
final readonly class PaneQuery
```

A query for panes that contacts tmux only when you call [`self::fetch()`](#libtmux-query-panequery-fetch).

[Source](../src/Query/PaneQuery.php#L14)

<a id="libtmux-query-panequery-explain"></a>

### `LibTmux\Query\PaneQuery::explain`

```php
public function explain(Pushdown $policy = Pushdown::Auto): QueryPlan
```

Describe the native predicate, local remainder and required projection before issuing any commands.

Example [`examples/query-plan.php`](../examples/query-plan.php).

```php
/**
 * @param Pushdown $policy Whether tmux or PHP evaluates the filter.
 */
```

[Declaring type](#libtmux-query-panequery) · [`LibTmux\Query\Pushdown`](#libtmux-query-pushdown) · [`LibTmux\Query\QueryPlan`](#libtmux-query-queryplan) · [Source](../src/Query/PaneQuery.php#L43)

<a id="libtmux-query-panequery-fetch"></a>

### `LibTmux\Query\PaneQuery::fetch`

```php
public function fetch(Pushdown $policy = Pushdown::Auto, ?Deadline $deadline = null, ?callable $cancelled = null): Selection
```

Capture a full server snapshot and return the matching physical panes.

When the snapshot contains panes and the plan has a native predicate,
fetch checks a separate tmux candidate listing against the snapshot's
pane rows in order. Changed candidates or a missing current target can
trigger a fresh query attempt. Up to three query attempts share the deadline.
If the last session disappears, a stable empty recapture returns an empty selection.

Throws [`UnsupportedPushdown`](#libtmux-exception-unsupportedpushdown). Inspect [`self::explain()`](#libtmux-query-panequery-explain) or allow automatic fallback.

Throws [`\LibTmux\Exception\IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). The snapshot or native candidate check could not stabilize within its attempt limit.

Throws [`\LibTmux\Exception\CommandFailed`](#libtmux-exception-commandfailed). Inspect [`\LibTmux\Exception\CommandFailed::diagnostics()`](#libtmux-exception-commandfailed-diagnostics) for tmux diagnostics.

Throws [`\LibTmux\Exception\EndpointUnavailable`](#libtmux-exception-endpointunavailable). No tmux server is running at the endpoint.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). tmux did not answer, or the call was cancelled or ran out of time.

```php
/**
 * @param Pushdown $policy Whether tmux or PHP evaluates the filter.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @return Selection<Pane>
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-query-panequery) · [`LibTmux\Query\Pushdown`](#libtmux-query-pushdown) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Query/PaneQuery.php#L68)

<a id="libtmux-query-panequery-matching"></a>

### `LibTmux\Query\PaneQuery::matching`

```php
public function matching(Filter $filter): self
```

Add a pane predicate to the existing query. Repeated calls combine predicates with AND.

```php
/**
 * @param Filter<Pane> $filter The condition that each pane must meet.
 */
```

[Declaring type](#libtmux-query-panequery) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [`LibTmux\Query\PaneQuery`](#libtmux-query-panequery) · [Source](../src/Query/PaneQuery.php#L28)

<a id="libtmux-query-pcrepattern"></a>

### `LibTmux\Query\PcrePattern`

```php
final readonly class PcrePattern
```

A PCRE pattern with its delimiters, checked when you create it.

[Source](../src/Query/PcrePattern.php#L11)

<a id="libtmux-query-pcrepattern-property-pattern"></a>

### `LibTmux\Query\PcrePattern::$pattern`

```php
public string $pattern
```

The pattern with its delimiters and modifiers, such as `/^vim$/i`.

[Declaring type](#libtmux-query-pcrepattern) · [Source](../src/Query/PcrePattern.php#L18)

<a id="libtmux-query-pcrepattern-construct"></a>

### `LibTmux\Query\PcrePattern::__construct`

```php
public function __construct(public string $pattern)
```

Check the pattern. An invalid one throws `InvalidArgumentException`.

```php
/**
 * @param string $pattern The pattern with its delimiters and modifiers, such as `/^vim$/i`.
 */
```

[Declaring type](#libtmux-query-pcrepattern) · [Source](../src/Query/PcrePattern.php#L18)

<a id="libtmux-query-pcrepattern-matches"></a>

### `LibTmux\Query\PcrePattern::matches`

```php
public function matches(string $bytes): bool
```

Return whether the pattern matches the bytes. It throws `RuntimeException` when PCRE cannot evaluate them, such
as invalid UTF-8 with the `u` modifier.

```php
/**
 * @param string $bytes The text to search.
 */
```

[Declaring type](#libtmux-query-pcrepattern) · [Source](../src/Query/PcrePattern.php#L31)

<a id="libtmux-query-placementfield"></a>

### `LibTmux\Query\PlacementField`

```php
final readonly class PlacementField extends Field
```

The placement of a pane: tiled or floating.

```php
/**
 * @extends Field<Pane>
 */
```

[`LibTmux\Query\Field`](#libtmux-query-field) · [Source](../src/Query/PlacementField.php#L15)

<a id="libtmux-query-placementfield-eq"></a>

### `LibTmux\Query\PlacementField::eq`

```php
public function eq(PlacementKind $kind): Filter
```

Match panes with this placement.

```php
/**
 * @param PlacementKind $kind The placement to compare with.
 * @return Filter<Pane>
 */
```

[Declaring type](#libtmux-query-placementfield) · [`LibTmux\Model\PlacementKind`](#libtmux-model-placementkind) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/PlacementField.php#L23)

<a id="libtmux-query-placementfield-in"></a>

### `LibTmux\Query\PlacementField::in`

```php
public function in(PlacementKind ...$kinds): Filter
```

Match panes with one of these placements. With no placements, nothing matches.

```php
/**
 * @param PlacementKind ...$kinds The placements to accept.
 * @return Filter<Pane>
 */
```

[Declaring type](#libtmux-query-placementfield) · [`LibTmux\Model\PlacementKind`](#libtmux-model-placementkind) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/PlacementField.php#L34)

<a id="libtmux-query-pushdown"></a>

### `LibTmux\Query\Pushdown`

```php
enum Pushdown
```

Where a pane query is evaluated. `Auto` gives tmux the part it can evaluate, `Never` evaluates everything in PHP,
and `Require` throws unless tmux can evaluate the whole filter.

[Source](../src/Query/Pushdown.php#L11)

<a id="libtmux-query-pushdown-auto"></a>

### `LibTmux\Query\Pushdown::Auto`

```php
case Auto
```

tmux evaluates the filter, or the first conditions of an `and` that it supports. PHP evaluates the rest.

[Declaring type](#libtmux-query-pushdown) · [Source](../src/Query/Pushdown.php#L16)

<a id="libtmux-query-pushdown-never"></a>

### `LibTmux\Query\Pushdown::Never`

```php
case Never
```

PHP evaluates the whole filter.

[Declaring type](#libtmux-query-pushdown) · [Source](../src/Query/Pushdown.php#L14)

<a id="libtmux-query-pushdown-require"></a>

### `LibTmux\Query\Pushdown::Require`

```php
case Require
```

tmux evaluates the whole filter. If it cannot, the query throws `UnsupportedPushdown` before it contacts tmux.

[Declaring type](#libtmux-query-pushdown) · [Source](../src/Query/Pushdown.php#L20)

<a id="libtmux-query-queryplan"></a>

### `LibTmux\Query\QueryPlan`

```php
final readonly class QueryPlan
```

How a pane query will run: the condition tmux evaluates, and the condition left for PHP.

[Source](../src/Query/QueryPlan.php#L11)

<a id="libtmux-query-queryplan-property-assumption"></a>

### `LibTmux\Query\QueryPlan::$assumption`

```php
public string $assumption = 'tmux 3.3a or later with checked pane fields'
```

What the plan expects of the tmux server, in words.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L38)

<a id="libtmux-query-queryplan-property-eligible"></a>

### `LibTmux\Query\QueryPlan::$eligible`

```php
public bool $eligible
```

Whether PHP has nothing left to evaluate, as [`Pushdown::Require`](#libtmux-query-pushdown-require) demands.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L32)

<a id="libtmux-query-queryplan-property-identity"></a>

### `LibTmux\Query\QueryPlan::$identity`

```php
public string $identity = 'physical pane ID in first-observed order'
```

How the query tells panes apart and orders them, in words.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L37)

<a id="libtmux-query-queryplan-property-localremainder"></a>

### `LibTmux\Query\QueryPlan::$localRemainder`

```php
public ?Expression $localRemainder
```

The part of the filter that PHP evaluates, or null when there is none.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L31)

<a id="libtmux-query-queryplan-property-nativeexpression"></a>

### `LibTmux\Query\QueryPlan::$nativeExpression`

```php
public ?Expression $nativeExpression
```

The part of the filter that tmux evaluates, or null when there is none.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L30)

<a id="libtmux-query-queryplan-property-nativepredicate"></a>

### `LibTmux\Query\QueryPlan::$nativePredicate`

```php
public ?string $nativePredicate
```

The tmux format that selects candidate panes, or null when there is none.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L29)

<a id="libtmux-query-queryplan-property-policy"></a>

### `LibTmux\Query\QueryPlan::$policy`

```php
public Pushdown $policy
```

The policy that the plan was made for.

[Declaring type](#libtmux-query-queryplan) · [`LibTmux\Query\Pushdown`](#libtmux-query-pushdown) · [Source](../src/Query/QueryPlan.php#L28)

<a id="libtmux-query-queryplan-property-projection"></a>

### `LibTmux\Query\QueryPlan::$projection`

```php
public array $projection
```

The tmux formats that the query reads for each pane. An older tmux leaves out those that it does not have.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L35)

<a id="libtmux-query-queryplan-property-reasons"></a>

### `LibTmux\Query\QueryPlan::$reasons`

```php
public array $reasons
```

Why PHP evaluates part of the filter. Empty when it evaluates none.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L34)

<a id="libtmux-query-queryplan-property-relationloads"></a>

### `LibTmux\Query\QueryPlan::$relationLoads`

```php
public array $relationLoads
```

The relations that the filter follows, such as `LibTmux\Model\Pane::window`.

[Declaring type](#libtmux-query-queryplan) · [Source](../src/Query/QueryPlan.php#L33)

<a id="libtmux-query-queryplan-property-target"></a>

### `LibTmux\Query\QueryPlan::$target`

```php
public string $target = Pane::class
```

The class of the objects that the query returns.

[Declaring type](#libtmux-query-queryplan) · [`LibTmux\Model\Pane`](#libtmux-model-pane) · [Source](../src/Query/QueryPlan.php#L36)

<a id="libtmux-query-queryplan-forpanes"></a>

### `LibTmux\Query\QueryPlan::forPanes`

```php
public static function forPanes(?Filter $filter, Pushdown $policy): self
```

Plan a pane query without contacting tmux. Without a filter, the query returns every pane.
[`PaneQuery::explain()`](#libtmux-query-panequery-explain) calls this for its own filter.

```php
/**
 * @param Filter<Pane>|null $filter
 */
```

[Declaring type](#libtmux-query-queryplan) · [`LibTmux\Query\QueryPlan`](#libtmux-query-queryplan) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [`LibTmux\Query\Pushdown`](#libtmux-query-pushdown) · [Source](../src/Query/QueryPlan.php#L47)

<a id="libtmux-query-selection"></a>

### `LibTmux\Query\Selection`

```php
final readonly class Selection implements IteratorAggregate, Countable
```

A typed list of snapshot objects, in the order they were observed. Narrow it, then read one object or all of them.

```php
/**
 * @template T of object
 * @implements IteratorAggregate<int, T>
 */
```

[Source](../src/Query/Selection.php#L22)

<a id="libtmux-query-selection-property-model"></a>

### `LibTmux\Query\Selection::$model`

```php
public string $model
```

The class or interface of the selected objects.

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L33)

<a id="libtmux-query-selection-construct"></a>

### `LibTmux\Query\Selection::__construct`

```php
public function __construct(public string $model, iterable $items)
```

Keep the items in their order. An item of another class throws `InvalidArgumentException`.

```php
/**
 * @param class-string<T> $model The class or interface of the selected objects.
 * @param iterable<T> $items
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L33)

<a id="libtmux-query-selection-count"></a>

### `LibTmux\Query\Selection::count`

```php
public function count(): int
```

Return the number of selected objects.

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L155)

<a id="libtmux-query-selection-exists"></a>

### `LibTmux\Query\Selection::exists`

```php
public function exists(): bool
```

Return whether the selection holds at least one object.

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L149)

<a id="libtmux-query-selection-filter"></a>

### `LibTmux\Query\Selection::filter`

```php
public function filter(callable $predicate): self
```

Keep the rows for which the predicate returns true, in their observed order.

```php
/**
 * @param callable(T): bool $predicate Return true to keep the object. Any result that is not a bool throws
 *     `UnexpectedValueException`.
 * @return self<T>
 */
```

[Declaring type](#libtmux-query-selection) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L65)

<a id="libtmux-query-selection-first"></a>

### `LibTmux\Query\Selection::first`

```php
public function first(): ?object
```

Return the first observed row, or null for an empty selection.

```php
/**
 * @return T|null
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L107)

<a id="libtmux-query-selection-getiterator"></a>

### `LibTmux\Query\Selection::getIterator`

```php
public function getIterator(): Traversable
```

Iterate over the selected objects in their observed order.

```php
/**
 * @return Traversable<int, T>
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L53)

<a id="libtmux-query-selection-map"></a>

### `LibTmux\Query\Selection::map`

```php
public function map(callable $transform): array
```

Transform the selected rows in their observed order.

```php
/**
 * @template U
 * @param callable(T): U $transform Returns the new value for one object.
 * @return list<U>
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L177)

<a id="libtmux-query-selection-matching"></a>

### `LibTmux\Query\Selection::matching`

```php
public function matching(Filter $filter): self
```

Apply a saved or local field filter to observations of its declared model.

Example [`examples/filter-exchange.php`](../examples/filter-exchange.php).

```php
/**
 * @param Filter<T> $filter The condition that each object must meet.
 * @return self<T>
 */
```

[Declaring type](#libtmux-query-selection) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L93)

<a id="libtmux-query-selection-one"></a>

### `LibTmux\Query\Selection::one`

```php
public function one(): object
```

Return the only matching row.

Throws [`NoMatchException`](#libtmux-exception-nomatchexception). The selection is empty. Use [`self::oneOrNull()`](#libtmux-query-selection-oneornull) when absence is expected.

Throws [`MultipleMatchesException`](#libtmux-exception-multiplematchesexception). Several rows matched. Narrow the selection with [`self::matching()`](#libtmux-query-selection-matching) or inspect [`self::toArray()`](#libtmux-query-selection-toarray).

Example [`examples/select-pane.php`](../examples/select-pane.php).

```php
/**
 * @return T
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L120)

<a id="libtmux-query-selection-oneornull"></a>

### `LibTmux\Query\Selection::oneOrNull`

```php
public function oneOrNull(): ?object
```

Return the only row, or null for an empty selection.

Throws [`MultipleMatchesException`](#libtmux-exception-multiplematchesexception). Several rows matched. Refine the predicate or iterate over the selection.

```php
/**
 * @return T|null
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L131)

<a id="libtmux-query-selection-toarray"></a>

### `LibTmux\Query\Selection::toArray`

```php
public function toArray(): array
```

Return the selected objects in their observed order.

```php
/**
 * @return list<T>
 */
```

[Declaring type](#libtmux-query-selection) · [Source](../src/Query/Selection.php#L165)

<a id="libtmux-query-sessionfields"></a>

### `LibTmux\Query\SessionFields`

```php
final class SessionFields
```

The fields of a session that a filter can compare.

[Source](../src/Query/SessionFields.php#L13)

<a id="libtmux-query-sessionfields-id"></a>

### `LibTmux\Query\SessionFields::id`

```php
public static function id(): IdField
```

Compare the tmux format `session_id`.

```php
/**
 * @return IdField<Session, SessionId>
 */
```

[Declaring type](#libtmux-query-sessionfields) · [`LibTmux\Query\SessionFields`](#libtmux-query-sessionfields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-session-id) · [Source](../src/Query/SessionFields.php#L20)

<a id="libtmux-query-sessionfields-linkcount"></a>

### `LibTmux\Query\SessionFields::linkCount`

```php
public static function linkCount(): IntField
```

Compare the tmux format `session_windows`.

```php
/**
 * @return IntField<Session>
 */
```

[Declaring type](#libtmux-query-sessionfields) · [`LibTmux\Query\SessionFields`](#libtmux-query-sessionfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-session-linkcount) · [Source](../src/Query/SessionFields.php#L40)

<a id="libtmux-query-sessionfields-name"></a>

### `LibTmux\Query\SessionFields::name`

```php
public static function name(): TextField
```

Compare the tmux format `session_name`.

```php
/**
 * @return TextField<Session>
 */
```

[Declaring type](#libtmux-query-sessionfields) · [`LibTmux\Query\SessionFields`](#libtmux-query-sessionfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-session-name) · [Source](../src/Query/SessionFields.php#L30)

<a id="libtmux-query-sessionfields-windowlinks"></a>

### `LibTmux\Query\SessionFields::windowLinks`

```php
public static function windowLinks(): ManyField
```

Test the session's window links with a filter for window links.

```php
/**
 * @return ManyField<Session, WindowLink>
 */
```

[Declaring type](#libtmux-query-sessionfields) · [`LibTmux\Query\SessionFields`](#libtmux-query-sessionfields) · [`LibTmux\Query\ManyField`](#libtmux-query-manyfield) · [Observation field](fields.md#field-session-windowlinks) · [Source](../src/Query/SessionFields.php#L50)

<a id="libtmux-query-textfield"></a>

### `LibTmux\Query\TextField`

```php
final readonly class TextField extends Field
```

A field that holds text.

```php
/**
 * @template T of Observation
 * @extends Field<T>
 */
```

[`LibTmux\Query\Field`](#libtmux-query-field) · [Source](../src/Query/TextField.php#L15)

<a id="libtmux-query-textfield-contains"></a>

### `LibTmux\Query\TextField::contains`

```php
public function contains(string $value): Filter
```

Match when the text contains these bytes. A filter that uses it cannot be saved with [`FilterCodec`](#libtmux-query-filtercodec).

```php
/**
 * @param string $value The text to find.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L45)

<a id="libtmux-query-textfield-endswith"></a>

### `LibTmux\Query\TextField::endsWith`

```php
public function endsWith(string $value): Filter
```

Match when the text ends with these bytes. A filter that uses it cannot be saved with [`FilterCodec`](#libtmux-query-filtercodec).

```php
/**
 * @param string $value The text that the value ends with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L68)

<a id="libtmux-query-textfield-eq"></a>

### `LibTmux\Query\TextField::eq`

```php
public function eq(string $value): Filter
```

Match when the text is exactly this value.

```php
/**
 * @param string $value The value to compare with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L23)

<a id="libtmux-query-textfield-in"></a>

### `LibTmux\Query\TextField::in`

```php
public function in(string ...$values): Filter
```

Match when the text is exactly one of these values. With no values, nothing matches.

```php
/**
 * @param string ...$values The values to accept.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L34)

<a id="libtmux-query-textfield-matches"></a>

### `LibTmux\Query\TextField::matches`

```php
public function matches(PcrePattern $pattern): Filter
```

Apply the supplied PCRE pattern to the local observation.

See [`FilterCodec::encode()`](#libtmux-query-filtercodec-encode).

```php
/**
 * @param PcrePattern $pattern The pattern to find in the value.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\PcrePattern`](#libtmux-query-pcrepattern) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L80)

<a id="libtmux-query-textfield-startswith"></a>

### `LibTmux\Query\TextField::startsWith`

```php
public function startsWith(string $value): Filter
```

Match a byte prefix in the local observation.

See [`FilterCodec::encode()`](#libtmux-query-filtercodec-encode).

```php
/**
 * @param string $value The text that the value begins with.
 * @return Filter<T>
 */
```

[Declaring type](#libtmux-query-textfield) · [`LibTmux\Query\Filter`](#libtmux-query-filter) · [Source](../src/Query/TextField.php#L57)

<a id="libtmux-query-windowfields"></a>

### `LibTmux\Query\WindowFields`

```php
final class WindowFields
```

The fields of a window that a filter can compare.

[Source](../src/Query/WindowFields.php#L13)

<a id="libtmux-query-windowfields-height"></a>

### `LibTmux\Query\WindowFields::height`

```php
public static function height(): IntField
```

Compare the tmux format `window_height`.

```php
/**
 * @return IntField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-window-height) · [Source](../src/Query/WindowFields.php#L50)

<a id="libtmux-query-windowfields-id"></a>

### `LibTmux\Query\WindowFields::id`

```php
public static function id(): IdField
```

Compare the tmux format `window_id`.

```php
/**
 * @return IdField<Window, WindowId>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-window-id) · [Source](../src/Query/WindowFields.php#L20)

<a id="libtmux-query-windowfields-name"></a>

### `LibTmux\Query\WindowFields::name`

```php
public static function name(): TextField
```

Compare the tmux format `window_name`.

```php
/**
 * @return TextField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-window-name) · [Source](../src/Query/WindowFields.php#L30)

<a id="libtmux-query-windowfields-panecount"></a>

### `LibTmux\Query\WindowFields::paneCount`

```php
public static function paneCount(): IntField
```

Compare the tmux format `window_panes`.

```php
/**
 * @return IntField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-window-panecount) · [Source](../src/Query/WindowFields.php#L60)

<a id="libtmux-query-windowfields-panes"></a>

### `LibTmux\Query\WindowFields::panes`

```php
public static function panes(): ManyField
```

Test the window's panes with a filter for panes.

```php
/**
 * @return ManyField<Window, Pane>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\ManyField`](#libtmux-query-manyfield) · [Observation field](fields.md#field-window-panes) · [Source](../src/Query/WindowFields.php#L100)

<a id="libtmux-query-windowfields-rawlayout"></a>

### `LibTmux\Query\WindowFields::rawLayout`

```php
public static function rawLayout(): TextField
```

Compare the tmux format `window_layout`.

```php
/**
 * @return TextField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-window-rawlayout) · [Source](../src/Query/WindowFields.php#L70)

<a id="libtmux-query-windowfields-rawvisiblelayout"></a>

### `LibTmux\Query\WindowFields::rawVisibleLayout`

```php
public static function rawVisibleLayout(): TextField
```

Compare the tmux format `window_visible_layout`.

```php
/**
 * @return TextField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\TextField`](#libtmux-query-textfield) · [Observation field](fields.md#field-window-rawvisiblelayout) · [Source](../src/Query/WindowFields.php#L80)

<a id="libtmux-query-windowfields-width"></a>

### `LibTmux\Query\WindowFields::width`

```php
public static function width(): IntField
```

Compare the tmux format `window_width`.

```php
/**
 * @return IntField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-window-width) · [Source](../src/Query/WindowFields.php#L40)

<a id="libtmux-query-windowfields-zoomed"></a>

### `LibTmux\Query\WindowFields::zoomed`

```php
public static function zoomed(): BoolField
```

Compare the tmux format `window_zoomed_flag`.

```php
/**
 * @return BoolField<Window>
 */
```

[Declaring type](#libtmux-query-windowfields) · [`LibTmux\Query\WindowFields`](#libtmux-query-windowfields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-window-zoomed) · [Source](../src/Query/WindowFields.php#L90)

<a id="libtmux-query-windowlinkfields"></a>

### `LibTmux\Query\WindowLinkFields`

```php
final class WindowLinkFields
```

The fields of a window link that a filter can compare.

[Source](../src/Query/WindowLinkFields.php#L15)

<a id="libtmux-query-windowlinkfields-active"></a>

### `LibTmux\Query\WindowLinkFields::active`

```php
public static function active(): BoolField
```

Compare the tmux format `window_active`.

```php
/**
 * @return BoolField<WindowLink>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\BoolField`](#libtmux-query-boolfield) · [Observation field](fields.md#field-windowlink-active) · [Source](../src/Query/WindowLinkFields.php#L52)

<a id="libtmux-query-windowlinkfields-index"></a>

### `LibTmux\Query\WindowLinkFields::index`

```php
public static function index(): IntField
```

Compare the tmux format `window_index`.

```php
/**
 * @return IntField<WindowLink>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\IntField`](#libtmux-query-intfield) · [Observation field](fields.md#field-windowlink-index) · [Source](../src/Query/WindowLinkFields.php#L42)

<a id="libtmux-query-windowlinkfields-session"></a>

### `LibTmux\Query\WindowLinkFields::session`

```php
public static function session(): OneField
```

Test the window link's session with a filter for sessions.

```php
/**
 * @return OneField<WindowLink, Session>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\OneField`](#libtmux-query-onefield) · [Observation field](fields.md#field-windowlink-session) · [Source](../src/Query/WindowLinkFields.php#L72)

<a id="libtmux-query-windowlinkfields-sessionid"></a>

### `LibTmux\Query\WindowLinkFields::sessionId`

```php
public static function sessionId(): IdField
```

Compare the tmux format `session_id`.

```php
/**
 * @return IdField<WindowLink, SessionId>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-windowlink-sessionid) · [Source](../src/Query/WindowLinkFields.php#L32)

<a id="libtmux-query-windowlinkfields-window"></a>

### `LibTmux\Query\WindowLinkFields::window`

```php
public static function window(): OneField
```

Test the window link's window with a filter for windows.

```php
/**
 * @return OneField<WindowLink, Window>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\OneField`](#libtmux-query-onefield) · [Observation field](fields.md#field-windowlink-window) · [Source](../src/Query/WindowLinkFields.php#L62)

<a id="libtmux-query-windowlinkfields-windowid"></a>

### `LibTmux\Query\WindowLinkFields::windowId`

```php
public static function windowId(): IdField
```

Compare the tmux format `window_id`.

```php
/**
 * @return IdField<WindowLink, WindowId>
 */
```

[Declaring type](#libtmux-query-windowlinkfields) · [`LibTmux\Query\WindowLinkFields`](#libtmux-query-windowlinkfields) · [`LibTmux\Query\IdField`](#libtmux-query-idfield) · [Observation field](fields.md#field-windowlink-windowid) · [Source](../src/Query/WindowLinkFields.php#L22)

<a id="libtmux-query-wireprofile"></a>

### `LibTmux\Query\WireProfile`

```php
enum WireProfile: string
```

The JSON format of a saved filter: the one for libtmux in Rust, or the one for TypeScript.

[Source](../src/Query/WireProfile.php#L8)

<a id="libtmux-query-wireprofile-rustv1"></a>

### `LibTmux\Query\WireProfile::RustV1`

```php
case RustV1 = 'rust-v1'
```

Version 1 of the Rust format. It cannot hold relations, null tests, patterns or matches on part of a text.

[Declaring type](#libtmux-query-wireprofile) · [Source](../src/Query/WireProfile.php#L11)

<a id="libtmux-query-wireprofile-typescriptv1"></a>

### `LibTmux\Query\WireProfile::TypeScriptV1`

```php
case TypeScriptV1 = 'ts-v1'
```

Version 1 of the TypeScript format. It can hold only an `eq()` on [`PaneFields::active()`](#libtmux-query-panefields-active).

[Declaring type](#libtmux-query-wireprofile) · [Source](../src/Query/WireProfile.php#L13)

<a id="libtmux-server"></a>

### `LibTmux\Server`

```php
final class Server
```

A connection to one tmux server. Start a private server with [`self::createPrivate()`](#libtmux-server-createprivate), or use a running one
through [`self::connect()`](#libtmux-server-connect). Call [`self::close()`](#libtmux-server-close) when you finish with either.

[Source](../src/Server.php#L48)

<a id="libtmux-server-property-endpointsource"></a>

### `LibTmux\Server::$endpointSource`

```php
public readonly string $endpointSource
```

How the socket was selected: `explicit` for an argument or a private server, `env-socket-path` for
`LIBTMUX_SOCKET_PATH`, `env-socket` for `LIBTMUX_SOCKET`, or `tmux-choice` when tmux selects it.

[Declaring type](#libtmux-server) · [Source](../src/Server.php#L62)

<a id="libtmux-server-property-socketpath"></a>

### `LibTmux\Server::$socketPath`

```php
public readonly ?string $socketPath
```

The absolute path of the socket, or null when the socket was selected by name or left to tmux.

[Declaring type](#libtmux-server) · [Source](../src/Server.php#L57)

<a id="libtmux-server-destruct"></a>

### `LibTmux\Server::__destruct`

```php
public function __destruct()
```

Close the handle if it is still open. Only [`self::close()`](#libtmux-server-close) reports a failed cleanup.

[Declaring type](#libtmux-server) · [Source](../src/Server.php#L497)

<a id="libtmux-server-batch"></a>

### `LibTmux\Server::batch`

```php
public function batch(array $commands, ?Deadline $deadline = null, ?callable $cancelled = null): array
```

Execute independently acknowledged managed commands in order.
A stopped batch leaves the remaining items unstarted. Inspect the state of each item before replaying effects.
Every item is unstarted when the first contact with tmux times out or is cancelled. Any other failure there throws.

Example [`examples/batch.php`](../examples/batch.php).

```php
/**
 * @param list<list<string>> $commands The commands in order, each written as {@link self::raw()} takes it.
 * @param ?Deadline $deadline When the whole batch must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @return list<BatchItem>
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PerformsActions.php#L147)

<a id="libtmux-server-close"></a>

### `LibTmux\Server::close`

```php
public function close(): void
```

Release this handle. Closing a private handle stops the daemon it owns. A borrowed daemon keeps running.
A program from [`self::startProgram()`](#libtmux-server-startprogram) that outlives the daemon's hang-up is ended as [`ProgramJob::close()`](#libtmux-programjob-close) ends it,
one program after another. Each one that ignores `SIGHUP` and `SIGTERM` adds a second and a half.

Example [`examples/ownership.php`](../examples/ownership.php).

```php
/**
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [Source](../src/Server.php#L461)

<a id="libtmux-server-connect"></a>

### `LibTmux\Server::connect`

```php
public static function connect(
        ?string $socketPath = null,
        ?string $socketName = null,
        string $executable = 'tmux',
        CommandRunner $runner = new SyncCommandRunner(),
    ): self
```

Open a borrowed handle. Its first operation contacts tmux. Closing it leaves the daemon running.

Pass either a socket path or a socket name. With neither, the library first checks
`LIBTMUX_SOCKET_PATH`, then `LIBTMUX_SOCKET` for a name. Otherwise tmux selects its socket.
Exact actions require a pinnable socket. A snapshot from an unpinnable path remains readable.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). Both a socket path and a socket name are given, or a value is blank.

See [`self::close()`](#libtmux-server-close).

Example [`examples/ownership.php`](../examples/ownership.php).

```php
/**
 * @param ?string $socketPath The path of the server's socket.
 * @param ?string $socketName The name of the socket, as `tmux -L` takes it.
 * @param string $executable The tmux program to run, as a name to find on `PATH` or a path.
 * @param CommandRunner $runner How to run tmux. {@link \LibTmux\Transport\RevoltRunner} lets other work continue
 *     meanwhile.
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Server`](#libtmux-server) · [`LibTmux\Transport\CommandRunner`](#libtmux-transport-commandrunner) · [`LibTmux\Transport\SyncCommandRunner`](#libtmux-transport-synccommandrunner) · [Source](../src/Server.php#L111)

<a id="libtmux-server-createprivate"></a>

### `LibTmux\Server::createPrivate`

```php
public static function createPrivate(
        string $executable = 'tmux',
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
        CommandRunner $runner = new SyncCommandRunner(),
    ): self
```

Start an isolated tmux daemon. Close the returned handle in finally to stop the daemon and release its socket.

Throws [`UnsupportedVersion`](#libtmux-exception-unsupportedversion). Choose a supported tmux executable.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Startup failed or was interrupted. Inspect the dispatch state and any diagnostics.

See [`self::close()`](#libtmux-server-close).

Example [`examples/quickstart.php`](../examples/quickstart.php).

Example [`examples/select-pane.php`](../examples/select-pane.php).

```php
/**
 * @param string $executable The tmux program to run, as a name to find on `PATH` or a path.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @param CommandRunner $runner How to run tmux. {@link \LibTmux\Transport\RevoltRunner} lets other work continue
 *     meanwhile.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Server`](#libtmux-server) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Transport\CommandRunner`](#libtmux-transport-commandrunner) · [`LibTmux\Transport\SyncCommandRunner`](#libtmux-transport-synccommandrunner) · [Source](../src/Server.php#L137)

<a id="libtmux-server-linkobservedwindow"></a>

### `LibTmux\Server::linkObservedWindow`

```php
public function linkObservedWindow(WindowRef $window, SessionRef $session, int $index, ?Deadline $deadline = null, ?callable $cancelled = null): void
```

Link an observed window at a nonnegative index in an observed session.

Take both references from the server's current generation and socket lease.
The active window stays selected. Grouped sessions share the new link.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The index is negative.

Throws [`WrongOrigin`](#libtmux-exception-wrongorigin). Use the server on which both targets were observed.

Throws [`StaleReference`](#libtmux-exception-stalereference). Take a fresh snapshot and select the intended targets again.

Throws [`UnverifiableTarget`](#libtmux-exception-unverifiabletarget). Connect to the actual socket in a trusted directory and observe both targets there.

Throws [`CommandFailed`](#libtmux-exception-commandfailed). Inspect the diagnostics for a missing target or an occupied index.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect [`TransportFailure::$dispatch`](#libtmux-exception-transportfailure-property-dispatch) before trying again. The link may already exist.

See [`Window::$ref`](#libtmux-model-window-property-ref).

See [`Session::$ref`](#libtmux-model-session-property-ref).

See [`link-window`](https://libtmux.org/tmux/latest/manual/link-window/).

Example [`examples/shared-links.php`](../examples/shared-links.php).

```php
/**
 * @param WindowRef $window The `ref` of the window to link.
 * @param SessionRef $session The `ref` of the session that gets the link.
 * @param int $index A free index in that session.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Model\WindowRef`](#libtmux-model-windowref) · [`LibTmux\Model\SessionRef`](#libtmux-model-sessionref) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PerformsActions.php#L117)

<a id="libtmux-server-linkwindow"></a>

### `LibTmux\Server::linkWindow`

```php
public function linkWindow(WindowId $window, SessionId $session, int $index, ?Deadline $deadline = null, ?callable $cancelled = null): void
```

Link a window by ID at a nonnegative index in the destination session.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The index is negative.

Throws [`CommandFailed`](#libtmux-exception-commandfailed). Inspect the diagnostics for a missing target or an occupied index.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect [`TransportFailure::$dispatch`](#libtmux-exception-transportfailure-property-dispatch) before trying again. The link may already exist.

See [`link-window`](https://libtmux.org/tmux/latest/manual/link-window/).

See [`self::linkObservedWindow()`](#libtmux-server-linkobservedwindow).

Example [`examples/shared-links.php`](../examples/shared-links.php).

```php
/**
 * @param WindowId $window The window to link.
 * @param SessionId $session The session that gets the link.
 * @param int $index A free index in that session.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/PerformsActions.php#L86)

<a id="libtmux-server-newsession"></a>

### `LibTmux\Server::newSession`

```php
public function newSession(
        string $name,
        Program|ShellCommand|null $program = null,
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
    ): SessionTarget
```

Create a detached session and return the session ID and first pane reported by tmux.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The name is empty or contains a NUL byte.

Throws [`LengthException`](https://www.php.net/class.lengthexception). The program is too long for one tmux command, at about 3,500 bytes of executable and arguments. Nothing was created.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). A lost creation reply can leave a session running. Inspect the server before repeating the request.

See [`new-session`](https://libtmux.org/tmux/latest/manual/new-session/).

```php
/**
 * @param string $name The name of the new session.
 * @param Program|ShellCommand|null $program What the pane runs. Null starts the default shell.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Transport\Program`](#libtmux-transport-program) · [`LibTmux\Transport\ShellCommand`](#libtmux-transport-shellcommand) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\SessionTarget`](#libtmux-sessiontarget) · [Source](../src/PerformsActions.php#L48)

<a id="libtmux-server-pane"></a>

### `LibTmux\Server::pane`

```php
public function pane(PaneId|PaneRef $target): PaneTarget
```

Bind a pane for operations. A numeric ID addresses the current daemon. An observed reference also checks its origin and generation.

Throws [`WrongOrigin`](#libtmux-exception-wrongorigin). Use the server on which the pane was observed.

Example [`examples/recover-reference.php`](../examples/recover-reference.php).

```php
/**
 * @param PaneId|PaneRef $target A pane ID, or the `ref` of a pane in a snapshot.
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Model\PaneId`](#libtmux-model-paneid) · [`LibTmux\Model\PaneRef`](#libtmux-model-paneref) · [`LibTmux\PaneTarget`](#libtmux-panetarget) · [Source](../src/TargetsPanes.php#L23)

<a id="libtmux-server-querypanes"></a>

### `LibTmux\Server::queryPanes`

```php
public function queryPanes(): PaneQuery
```

Prepare a pane query. The query reads the server when [`PaneQuery::fetch()`](#libtmux-query-panequery-fetch) is called.

Example [`examples/query-plan.php`](../examples/query-plan.php).

[Declaring type](#libtmux-server) · [`LibTmux\Query\PaneQuery`](#libtmux-query-panequery) · [Source](../src/PlansQueries.php#L25)

<a id="libtmux-server-raw"></a>

### `LibTmux\Server::raw`

```php
public function raw(array $arguments, ?Deadline $deadline = null, ?callable $cancelled = null): string
```

Run one tmux command and return its standard output.

The library accepts these commands and forms:

- `list-sessions` and `list-clients`, alone or with `-F` and a format.
- `list-windows` and `list-panes`, alone, with `-F` and a format, or with `-a -F` and a format.
- `display-message -p` with a format.
- `has-session -t` with a session ID.
- `show-options -gqv` with an option name that starts with `@`, and `set-option -g` with such a name and a value.
- `show-buffer -b` and `delete-buffer -b` with a buffer name.
- `set-buffer -b` with a buffer name and its text, or with a buffer name, `-n` and a new name.
- `run-shell` with one shell command.
- `break-pane -d -s` with a pane ID.

A format is one of `#{version}`, `#{pid}`, `#{start_time}`, `#{session_id}`, `#{session_name}`, `#{window_id}`,
`#{window_index}`, `#{pane_id}`, `#{pane_title}` and `#{client_name}`.

Throws [`CommandFailed`](#libtmux-exception-commandfailed). Inspect [`CommandFailed::diagnostics()`](#libtmux-exception-commandfailed-diagnostics) for the client output.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The command or its form is not in the list above.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect [`TransportFailure::$dispatch`](#libtmux-exception-transportfailure-property-dispatch) before retrying a command with side effects.

```php
/**
 * @phpstan-impure
 * @param list<string> $arguments The command name, then each argument on its own.
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/Server.php#L175)

<a id="libtmux-server-snapshot"></a>

### `LibTmux\Server::snapshot`

```php
public function snapshot(
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
        bool $partial = false,
        array $omit = [],
    ): Snapshot
```

Read sessions, window links, physical panes and clients into one immutable observation.
Membership changes during listing cause up to three capture attempts within the same deadline.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). `$omit` names a field that cannot be left out.

Throws [`\LibTmux\Exception\EndpointUnavailable`](#libtmux-exception-endpointunavailable). No tmux server is running at the endpoint.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). tmux did not answer, or the call was cancelled or ran out of time.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use partial: true to inspect [`Snapshot::$diagnostics`](#libtmux-snapshot-property-diagnostics) and the observed rows after those attempts.

Throws [`UnexpectedValueException`](https://www.php.net/class.unexpectedvalueexception). A floating pane is open on a tmux 3.7 release. Close it, or use tmux 3.8.

See [`Snapshot::panes()`](#libtmux-snapshot-panes).

See [`Snapshot::paneRows()`](#libtmux-snapshot-panerows).

Example [`examples/shared-links.php`](../examples/shared-links.php).

```php
/**
 * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @param bool $partial Return what was read when membership keeps changing, instead of throwing.
 * @param list<string> $omit Fields to leave out: `pane_dead_status`, `window_zoomed_flag` or `window_visible_layout`.
 *     Reading one that was left out throws `UnloadedField`.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Snapshot`](#libtmux-snapshot) · [Source](../src/ReadsSnapshots.php#L41)

<a id="libtmux-server-startprogram"></a>

### `LibTmux\Server::startProgram`

```php
public function startProgram(Program $program, ?Deadline $deadline = null, ?callable $cancelled = null): ProgramJob
```

Start a program on its own terminal in this private server and retain the launch attempt's final screen and status.
Exit 126 or 127 can also indicate that the launcher could not execute the requested program.

The daemon must be tmux 3.7 or later, and the PHP CLI and daemon must share a Linux devpts mount. Processes under the same UID can
change the private launch files. A PHP process crash releases its terminal pin and ends its ability to recover the job.

`/bin/sh` waits on the terminal until the library has checked it, and then becomes the program. A shell sets its own
variables anew, such as `IFS` and `OPTIND`, and dash drops a variable whose name is no shell name, such as `FOO-BAR`.
Where `/bin/sh` is bash, the output can begin with its own lines: a warning when it cannot load the locale of `LC_ALL`,
and a trace when `SHELLOPTS` holds `xtrace`. If you export `SHELLOPTS`, the program also finds the launcher's own options
in it, `errexit`, `nounset` and `posix`.

One server handle has room for six open jobs, and for one fewer with each session that [`Server::watchOutput()`](#libtmux-server-watchoutput) watches.
A job keeps its place until it is closed, also after its program has ended, and a failed start until it is recovered.
All server handles on one event loop share 31 places, and each private server takes one of them.

The private server does not read your tmux configuration. If another client sets a hook on it, that hook can make a start,
a wait or a close fail, or add its output to the result. A hook that splits the new window makes every start fail and
leaves its session behind. Close the server to remove what such a start left.

On tmux 3.7 through 3.7c (tmux 3.5 through 3.7c are affected for ordinary commands too), a hook can also end the daemon
with every session on it. That happens when your deadline or your cancellation ends a tmux command of the library while a
`run-shell` of that hook still runs, and the `run-shell` then prints something or fails. It goes for every command of a
start, a wait or a call on the pane, and for the five seconds that a call without a deadline has. The library ends no
command there for a reason of its own.

Throws [`UnsupportedFeature`](#libtmux-exception-unsupportedfeature). Use a private server on tmux 3.7 or later from a Linux PHP CLI process.

Throws [`LengthException`](https://www.php.net/class.lengthexception). The program is too long for one tmux command, at about 1,400 bytes of executable and arguments. Nothing was started.

Throws [`\LibTmux\Exception\ProgramStartFailed`](#libtmux-exception-programstartfailed). Recover the original operation before attempting another launch.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). The server handle has no room for another job, or the launch was cancelled, ran out of time or could not reach the server. Nothing was started.

See [`ProgramJob::wait()`](#libtmux-programjob-wait).

Example [`examples/retained-program.php`](../examples/retained-program.php).

```php
/**
 * @param Program $program The program and its arguments.
 * @param ?Deadline $deadline When the program must have started. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @phpstan-impure
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Transport\Program`](#libtmux-transport-program) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\ProgramJob`](#libtmux-programjob) · [Source](../src/RunsPrograms.php#L57)

<a id="libtmux-server-watchoutput"></a>

### `LibTmux\Server::watchOutput`

```php
public function watchOutput(?Session $session = null, ?Deadline $deadline = null, ?callable $cancelled = null): OutputSubscription
```

Observe output from the physical panes in a captured session. Install revolt/event-loop and select RevoltRunner.

Pane membership is fixed when the subscriber opens. See [subscription limits](#libtmux-outputsubscription)
and [loss reasons and recovery](#libtmux-exception-outputlost-property-reason).

Throws [`UnsupportedFeature`](#libtmux-exception-unsupportedfeature). Select a qualified matching tmux client and daemon.

Throws [`\LibTmux\Exception\OutputLimitExceeded`](#libtmux-exception-outputlimitexceeded). The subscriber count or frozen pane membership exceeds its allowance.

Throws [`\LibTmux\Exception\OutputLost`](#libtmux-exception-outputlost). The attach stream or final client identity could not be verified.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). The session changed after the snapshot, or tmux did not answer.

Example [`examples/watch-output.php`](../examples/watch-output.php).

See [`capabilities.json`](../capabilities.json).

See [`OutputSubscription::next()`](#libtmux-outputsubscription-next).

```php
/**
 * @param ?Session $session A session from a snapshot of this server. Null throws `UnsupportedFeature`.
 * @param ?Deadline $deadline When the subscription must be open. Null allows five seconds.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 */
```

[Declaring type](#libtmux-server) · [`LibTmux\Model\Session`](#libtmux-model-session) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\OutputSubscription`](#libtmux-outputsubscription) · [Source](../src/PerformsActions.php#L201)

<a id="libtmux-sessiontarget"></a>

### `LibTmux\SessionTarget`

```php
final readonly class SessionTarget
```

The ID of a new session and its first pane, ready for input.

[Source](../src/SessionTarget.php#L10)

<a id="libtmux-sessiontarget-property-id"></a>

### `LibTmux\SessionTarget::$id`

```php
public SessionId $id
```

The ID of the new session.

[Declaring type](#libtmux-sessiontarget) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [Source](../src/SessionTarget.php#L18)

<a id="libtmux-sessiontarget-property-pane"></a>

### `LibTmux\SessionTarget::$pane`

```php
public PaneTarget $pane
```

The first pane of the session.

[Declaring type](#libtmux-sessiontarget) · [`LibTmux\PaneTarget`](#libtmux-panetarget) · [Source](../src/SessionTarget.php#L18)

<a id="libtmux-sessiontarget-construct"></a>

### `LibTmux\SessionTarget::__construct`

```php
public function __construct(public SessionId $id, public PaneTarget $pane)
```

Created by [`Server::newSession()`](#libtmux-server-newsession).

```php
/**
 * @param SessionId $id The ID of the new session.
 * @param PaneTarget $pane The first pane of the session.
 */
```

[Declaring type](#libtmux-sessiontarget) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [`LibTmux\PaneTarget`](#libtmux-panetarget) · [Source](../src/SessionTarget.php#L18)

<a id="libtmux-snapshot"></a>

### `LibTmux\Snapshot`

```php
final readonly class Snapshot
```

An immutable record of a server's sessions, windows, panes and clients, read together.

```php
/**
 * @phpstan-type Row array<string, string|int|bool|null>
 */
```

[Source](../src/Snapshot.php#L27)

<a id="libtmux-snapshot-property-captureend"></a>

### `LibTmux\Snapshot::$captureEnd`

```php
public float $captureEnd
```

When the capture ended, in seconds of the same clock as `captureStart`.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L72)

<a id="libtmux-snapshot-property-capturestart"></a>

### `LibTmux\Snapshot::$captureStart`

```php
public float $captureStart
```

When the capture began, in seconds of the monotonic clock. It is not a time of day.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L71)

<a id="libtmux-snapshot-property-diagnostics"></a>

### `LibTmux\Snapshot::$diagnostics`

```php
public array $diagnostics
```

The problems found in the capture, such as lists that disagree, one message each. Empty for a complete snapshot.

```php
/**
 * @var list<string>
 */
```

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L46)

<a id="libtmux-snapshot-property-generation"></a>

### `LibTmux\Snapshot::$generation`

```php
public string $generation
```

Identifies the tmux daemon that was read. A replacement daemon has another value.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L69)

<a id="libtmux-snapshot-property-leaseid"></a>

### `LibTmux\Snapshot::$leaseId`

```php
public ?string $leaseId = null
```

Identifies the pinned socket, or null when it could not be pinned. Without it, a server refuses the references from this snapshot.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L79)

<a id="libtmux-snapshot-property-origin"></a>

### `LibTmux\Snapshot::$origin`

```php
public string $origin
```

A hash of how the server selected its socket. References from this snapshot carry it.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L68)

<a id="libtmux-snapshot-property-projection"></a>

### `LibTmux\Snapshot::$projection`

```php
public array $projection
```

The tmux formats that each list command reads, keyed by command, such as `list-panes`.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L73)

<a id="libtmux-snapshot-property-release"></a>

### `LibTmux\Snapshot::$release`

```php
public string $release
```

The version of the tmux daemon, such as `3.8`.

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L70)

<a id="libtmux-snapshot-clients"></a>

### `LibTmux\Snapshot::clients`

```php
public function clients(): Selection
```

Select connected client observations from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedClients()`](#libtmux-snapshot-observedclients) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<Client>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L375)

<a id="libtmux-snapshot-complete"></a>

### `LibTmux\Snapshot::complete`

```php
public function complete(?string $scope = null): bool
```

Check the whole observation or the membership of one model.

```php
/**
 * @param class-string|null $scope Observation model, or PaneRow for contextual membership.
 */
```

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L221)

<a id="libtmux-snapshot-observedclients"></a>

### `LibTmux\Snapshot::observedClients`

```php
public function observedClients(): Selection
```

Read captured connected client observations even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<Client>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L388)

<a id="libtmux-snapshot-observedpanerows"></a>

### `LibTmux\Snapshot::observedPaneRows`

```php
public function observedPaneRows(): Selection
```

Read captured pane occurrences on each session's window links even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<PaneRow>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L364)

<a id="libtmux-snapshot-observedpanes"></a>

### `LibTmux\Snapshot::observedPanes`

```php
public function observedPanes(): Selection
```

Read captured distinct physical panes in first-observed order even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<Pane>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L340)

<a id="libtmux-snapshot-observedsessions"></a>

### `LibTmux\Snapshot::observedSessions`

```php
public function observedSessions(): Selection
```

Read captured sessions even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<Session>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L268)

<a id="libtmux-snapshot-observedwindowlinks"></a>

### `LibTmux\Snapshot::observedWindowLinks`

```php
public function observedWindowLinks(): Selection
```

Read captured window occurrences, retaining their session and index even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<WindowLink>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L316)

<a id="libtmux-snapshot-observedwindows"></a>

### `LibTmux\Snapshot::observedWindows`

```php
public function observedWindows(): Selection
```

Read captured distinct physical windows even when the membership check failed.

See [`self::complete()`](#libtmux-snapshot-complete).

```php
/**
 * @return Selection<Window>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L292)

<a id="libtmux-snapshot-panerows"></a>

### `LibTmux\Snapshot::paneRows`

```php
public function paneRows(): Selection
```

Select pane occurrences on each session's window links from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedPaneRows()`](#libtmux-snapshot-observedpanerows) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<PaneRow>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L351)

<a id="libtmux-snapshot-panes"></a>

### `LibTmux\Snapshot::panes`

```php
public function panes(): Selection
```

Select distinct physical panes in first-observed order from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedPanes()`](#libtmux-snapshot-observedpanes) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<Pane>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L327)

<a id="libtmux-snapshot-requirecomplete"></a>

### `LibTmux\Snapshot::requireComplete`

```php
public function requireComplete(?string $scope = null): void
```

Require consistent membership before depending on a count or absence.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Inspect [`self::$diagnostics`](#libtmux-snapshot-property-diagnostics) or take a fresh snapshot.

```php
/**
 * @param class-string|null $scope The kind of object to check, or null for the whole snapshot.
 */
```

[Declaring type](#libtmux-snapshot) · [Source](../src/Snapshot.php#L232)

<a id="libtmux-snapshot-sessionbyid"></a>

### `LibTmux\Snapshot::sessionById`

```php
public function sessionById(SessionId $id): Session
```

Look up a session by ID in this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). The session scope is incomplete or this snapshot has no such session.

```php
/**
 * @param SessionId $id The ID to find.
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Model\SessionId`](#libtmux-model-sessionid) · [`LibTmux\Model\Session`](#libtmux-model-session) · [Source](../src/Snapshot.php#L412)

<a id="libtmux-snapshot-sessions"></a>

### `LibTmux\Snapshot::sessions`

```php
public function sessions(): Selection
```

Select sessions from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedSessions()`](#libtmux-snapshot-observedsessions) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<Session>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L255)

<a id="libtmux-snapshot-windowbyid"></a>

### `LibTmux\Snapshot::windowById`

```php
public function windowById(WindowId $id): Window
```

Look up a physical window by ID in this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). The window scope is incomplete or this snapshot has no such window.

```php
/**
 * @param WindowId $id The ID to find.
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Model\WindowId`](#libtmux-model-windowid) · [`LibTmux\Model\Window`](#libtmux-model-window) · [Source](../src/Snapshot.php#L399)

<a id="libtmux-snapshot-windowlinks"></a>

### `LibTmux\Snapshot::windowLinks`

```php
public function windowLinks(): Selection
```

Select window occurrences, retaining their session and index from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedWindowLinks()`](#libtmux-snapshot-observedwindowlinks) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<WindowLink>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L303)

<a id="libtmux-snapshot-windows"></a>

### `LibTmux\Snapshot::windows`

```php
public function windows(): Selection
```

Select distinct physical windows from this snapshot.

Throws [`IncompleteSnapshot`](#libtmux-exception-incompletesnapshot). Use [`self::observedWindows()`](#libtmux-snapshot-observedwindows) to inspect the captured rows when membership is incomplete.

```php
/**
 * @return Selection<Window>
 */
```

[Declaring type](#libtmux-snapshot) · [`LibTmux\Query\Selection`](#libtmux-query-selection) · [Source](../src/Snapshot.php#L279)

<a id="libtmux-transport-commandresult"></a>

### `LibTmux\Transport\CommandResult`

```php
final readonly class CommandResult
```

What a finished command returned: its exit code, output, duration and any signal that ended it.

[Source](../src/Transport/CommandResult.php#L8)

<a id="libtmux-transport-commandresult-property-argv"></a>

### `LibTmux\Transport\CommandResult::$argv`

```php
public array $argv
```

The program and its arguments.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L22)

<a id="libtmux-transport-commandresult-property-dispatch"></a>

### `LibTmux\Transport\CommandResult::$dispatch`

```php
public DispatchState $dispatch = DispatchState::Replied
```

How far the command got. The server treats all but `Replied` as a lost reply.

[Declaring type](#libtmux-transport-commandresult) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Transport/CommandResult.php#L28)

<a id="libtmux-transport-commandresult-property-durationseconds"></a>

### `LibTmux\Transport\CommandResult::$durationSeconds`

```php
public float $durationSeconds
```

The time from the call to the result, in seconds.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L26)

<a id="libtmux-transport-commandresult-property-exitcode"></a>

### `LibTmux\Transport\CommandResult::$exitCode`

```php
public int $exitCode
```

The exit code. The built-in runners report 128 plus the signal number after a signal.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L23)

<a id="libtmux-transport-commandresult-property-stderr"></a>

### `LibTmux\Transport\CommandResult::$stderr`

```php
public string $stderr
```

The standard error. Only its last bytes when `OutputPolicy::$onStderr` received it.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L25)

<a id="libtmux-transport-commandresult-property-stdout"></a>

### `LibTmux\Transport\CommandResult::$stdout`

```php
public string $stdout
```

The standard output. Only its last bytes when `OutputPolicy::$onStdout` received it.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L24)

<a id="libtmux-transport-commandresult-property-terminationsignal"></a>

### `LibTmux\Transport\CommandResult::$terminationSignal`

```php
public ?int $terminationSignal = null
```

The number of the signal that ended the process, or null when it exited.

[Declaring type](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandResult.php#L27)

<a id="libtmux-transport-commandresult-construct"></a>

### `LibTmux\Transport\CommandResult::__construct`

```php
public function __construct(
        public array $argv,
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public float $durationSeconds,
        public ?int $terminationSignal = null,
        public DispatchState $dispatch = DispatchState::Replied,
    )
```

Return this from your own [`CommandRunner`](#libtmux-transport-commandrunner) when the command has ended.

```php
/**
 * @param non-empty-list<string> $argv The program and its arguments.
 * @param int $exitCode The exit code. The built-in runners report 128 plus the signal number after a signal.
 * @param string $stdout The standard output. Only its last bytes when `OutputPolicy::$onStdout` received it.
 * @param string $stderr The standard error. Only its last bytes when `OutputPolicy::$onStderr` received it.
 * @param float $durationSeconds The time from the call to the result, in seconds.
 * @param ?int $terminationSignal The number of the signal that ended the process, or null when it exited.
 * @param DispatchState $dispatch How far the command got. The server treats all but `Replied` as a lost reply.
 */
```

[Declaring type](#libtmux-transport-commandresult) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Transport/CommandResult.php#L21)

<a id="libtmux-transport-commandrunner"></a>

### `LibTmux\Transport\CommandRunner`

```php
interface CommandRunner
```

How a [`\LibTmux\Server`](#libtmux-server) runs commands. Pass your own to use another event loop or to record commands.

[Source](../src/Transport/CommandRunner.php#L8)

<a id="libtmux-transport-commandrunner-run"></a>

### `LibTmux\Transport\CommandRunner::run`

```php
public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult
```

Run one argv vector with a common deadline and separate stdout and stderr budgets.
Built-in runners inherit process variables. On the CLI, values in `$_ENV` take precedence.
Caller overrides take precedence over both. An override of `false` removes the variable.
The child may ignore part of stdin. Both built-ins still collect its reply.
A descendant holding a pipe past the drain limit causes a transport failure
with the observed exit code and signal.

Throws [`\LibTmux\Exception\TransportFailure`](#libtmux-exception-transportfailure). Inspect the dispatch state before retrying a command that can have effects.

```php
/**
 * @phpstan-impure
 * @param non-empty-list<string> $argv The program and its arguments.
 * @param Deadline $deadline When the call must finish.
 * @param array<string, string|false> $environment Variables to set for the child, or `false` to remove one.
 * @param string $stdin The bytes to give the child as standard input.
 * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
 * @param OutputPolicy $output How much output to accept, and callbacks for it.
 */
```

[Declaring type](#libtmux-transport-commandrunner) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Transport\OutputPolicy`](#libtmux-transport-outputpolicy) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/Transport/CommandRunner.php#L27)

<a id="libtmux-transport-deadline"></a>

### `LibTmux\Transport\Deadline`

```php
final readonly class Deadline
```

The time by which an operation and every command it sends must finish.

Leave time for the hooks that are set on the server. On tmux 3.5 through 3.7c, the whole daemon ends if a deadline or a
cancellation ends any command that waits for a `run-shell` of a hook, and that `run-shell` then prints something or fails.

[Source](../src/Transport/Deadline.php#L18)

<a id="libtmux-transport-deadline-afterseconds"></a>

### `LibTmux\Transport\Deadline::afterSeconds`

```php
public static function afterSeconds(float $seconds): self
```

Create a monotonic deadline from a finite, nonnegative duration.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). The duration is negative, infinite or not a number.

```php
/**
 * @param float $seconds The time from now, in seconds.
 */
```

[Declaring type](#libtmux-transport-deadline) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [Source](../src/Transport/Deadline.php#L28)

<a id="libtmux-transport-deadline-check"></a>

### `LibTmux\Transport\Deadline::check`

```php
public function check(?callable $cancelled = null, DispatchState $dispatch = DispatchState::NotStarted): void
```

Check cancellation and remaining time at the given dispatch state.

Throws [`CancelledBeforeDispatch`](#libtmux-exception-cancelledbeforedispatch). The caller cancelled before dispatch.

Throws [`Cancelled`](#libtmux-exception-cancelled). A command may already have started. Inspect its dispatch state.

Throws [`TimedOut`](#libtmux-exception-timedout). The deadline expired. Inspect the dispatch state before repeating effects.

```php
/**
 * @param (callable(): bool)|null $cancelled Return true to cancel.
 * @param DispatchState $dispatch How far the command got, which the exception reports.
 */
```

[Declaring type](#libtmux-transport-deadline) · [`LibTmux\Transport\DispatchState`](#libtmux-transport-dispatchstate) · [Source](../src/Transport/Deadline.php#L52)

<a id="libtmux-transport-deadline-remainingseconds"></a>

### `LibTmux\Transport\Deadline::remainingSeconds`

```php
public function remainingSeconds(): float
```

Return the seconds that are left, or 0.0 after the deadline.

[Declaring type](#libtmux-transport-deadline) · [Source](../src/Transport/Deadline.php#L38)

<a id="libtmux-transport-dispatchstate"></a>

### `LibTmux\Transport\DispatchState`

```php
enum DispatchState
```

How far a command got before a failure. After `Started` it may have taken effect, so inspect tmux before repeating it.

[Source](../src/Transport/DispatchState.php#L8)

<a id="libtmux-transport-dispatchstate-notstarted"></a>

### `LibTmux\Transport\DispatchState::NotStarted`

```php
case NotStarted
```

The command was not sent, so it had no effect.

[Declaring type](#libtmux-transport-dispatchstate) · [Source](../src/Transport/DispatchState.php#L11)

<a id="libtmux-transport-dispatchstate-replied"></a>

### `LibTmux\Transport\DispatchState::Replied`

```php
case Replied
```

The command finished and replied. The reply can still be an error.

[Declaring type](#libtmux-transport-dispatchstate) · [Source](../src/Transport/DispatchState.php#L15)

<a id="libtmux-transport-dispatchstate-started"></a>

### `LibTmux\Transport\DispatchState::Started`

```php
case Started
```

The command was started but gave no complete reply, so it may have taken effect.

[Declaring type](#libtmux-transport-dispatchstate) · [Source](../src/Transport/DispatchState.php#L13)

<a id="libtmux-transport-key"></a>

### `LibTmux\Transport\Key`

```php
enum Key: string
```

A key that [`\LibTmux\PaneTarget::sendKeys()`](#libtmux-panetarget-sendkeys) sends by name.

[Source](../src/Transport/Key.php#L8)

<a id="libtmux-transport-key-backspace"></a>

### `LibTmux\Transport\Key::Backspace`

```php
case Backspace = 'BSpace'
```

The Backspace key, which tmux calls `BSpace`.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L17)

<a id="libtmux-transport-key-ctrlc"></a>

### `LibTmux\Transport\Key::CtrlC`

```php
case CtrlC = 'C-c'
```

Ctrl+C, which a terminal normally turns into an interrupt.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L29)

<a id="libtmux-transport-key-ctrld"></a>

### `LibTmux\Transport\Key::CtrlD`

```php
case CtrlD = 'C-d'
```

Ctrl+D, which a terminal normally reads as the end of the input.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L31)

<a id="libtmux-transport-key-down"></a>

### `LibTmux\Transport\Key::Down`

```php
case Down = 'Down'
```

The down arrow key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L27)

<a id="libtmux-transport-key-enter"></a>

### `LibTmux\Transport\Key::Enter`

```php
case Enter = 'Enter'
```

The Enter key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L11)

<a id="libtmux-transport-key-escape"></a>

### `LibTmux\Transport\Key::Escape`

```php
case Escape = 'Escape'
```

The Escape key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L13)

<a id="libtmux-transport-key-left"></a>

### `LibTmux\Transport\Key::Left`

```php
case Left = 'Left'
```

The left arrow key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L21)

<a id="libtmux-transport-key-right"></a>

### `LibTmux\Transport\Key::Right`

```php
case Right = 'Right'
```

The right arrow key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L23)

<a id="libtmux-transport-key-space"></a>

### `LibTmux\Transport\Key::Space`

```php
case Space = 'Space'
```

The space bar.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L19)

<a id="libtmux-transport-key-tab"></a>

### `LibTmux\Transport\Key::Tab`

```php
case Tab = 'Tab'
```

The Tab key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L15)

<a id="libtmux-transport-key-up"></a>

### `LibTmux\Transport\Key::Up`

```php
case Up = 'Up'
```

The up arrow key.

[Declaring type](#libtmux-transport-key) · [Source](../src/Transport/Key.php#L25)

<a id="libtmux-transport-outputpolicy"></a>

### `LibTmux\Transport\OutputPolicy`

```php
final readonly class OutputPolicy
```

How much output a command may return, and callbacks that receive the output as it arrives.

[Source](../src/Transport/OutputPolicy.php#L11)

<a id="libtmux-transport-outputpolicy-property-onstderr"></a>

### `LibTmux\Transport\OutputPolicy::$onStderr`

```php
public ?Closure $onStderr
```

Receives each piece of standard error as it arrives. When null, the result keeps the complete output.

```php
/**
 * @var (Closure(string): void)|null
 */
```

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L25)

<a id="libtmux-transport-outputpolicy-property-onstdout"></a>

### `LibTmux\Transport\OutputPolicy::$onStdout`

```php
public ?Closure $onStdout
```

Receives each piece of standard output as it arrives. When null, the result keeps the complete output.

```php
/**
 * @var (Closure(string): void)|null
 */
```

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L18)

<a id="libtmux-transport-outputpolicy-property-stderrlimit"></a>

### `LibTmux\Transport\OutputPolicy::$stderrLimit`

```php
public int $stderrLimit = 65_536
```

The most bytes of standard error to accept. More throws `OutputLimitExceeded`.

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L37)

<a id="libtmux-transport-outputpolicy-property-stdoutlimit"></a>

### `LibTmux\Transport\OutputPolicy::$stdoutLimit`

```php
public int $stdoutLimit = 8_388_608
```

The most bytes of standard output to accept. More throws `OutputLimitExceeded`.

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L36)

<a id="libtmux-transport-outputpolicy-property-tailbytes"></a>

### `LibTmux\Transport\OutputPolicy::$tailBytes`

```php
public int $tailBytes = 4096
```

How many of the last bytes to keep of a stream that has a callback. 0 keeps none.

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L38)

<a id="libtmux-transport-outputpolicy-construct"></a>

### `LibTmux\Transport\OutputPolicy::__construct`

```php
public function __construct(
        public int $stdoutLimit = 8_388_608,
        public int $stderrLimit = 65_536,
        public int $tailBytes = 4096,
        ?callable $onStdout = null,
        ?callable $onStderr = null,
    )
```

A streamed pipe retains its diagnostic tail. An unstreamed pipe retains its complete output.

```php
/**
 * @param int $stdoutLimit The most bytes of standard output to accept. More throws `OutputLimitExceeded`.
 * @param int $stderrLimit The most bytes of standard error to accept. More throws `OutputLimitExceeded`.
 * @param int $tailBytes How many of the last bytes to keep of a stream that has a callback. 0 keeps none.
 * @param (callable(string): void)|null $onStdout Receives each piece of standard output as it arrives.
 * @param (callable(string): void)|null $onStderr Receives each piece of standard error as it arrives.
 */
```

[Declaring type](#libtmux-transport-outputpolicy) · [Source](../src/Transport/OutputPolicy.php#L35)

<a id="libtmux-transport-program"></a>

### `LibTmux\Transport\Program`

```php
final readonly class Program
```

A program and its arguments, run in a pane without a shell.

[Source](../src/Transport/Program.php#L10)

<a id="libtmux-transport-program-property-arguments"></a>

### `LibTmux\Transport\Program::$arguments`

```php
public array $arguments
```

The argument list for tmux. A program without arguments starts through `/usr/bin/env`.

[Declaring type](#libtmux-transport-program) · [Source](../src/Transport/Program.php#L16)

<a id="libtmux-transport-program-argv"></a>

### `LibTmux\Transport\Program::argv`

```php
public static function argv(string $executable, string ...$arguments): self
```

Keep each argument separate when tmux starts a program. Arguments must be free of NUL bytes. An executable with no arguments cannot contain an equals sign.

A program travels in one tmux command of 15,000 bytes, beside the library's guards. Each byte of the executable and
its arguments takes four bytes there, and each argument three more. With few arguments,
[`\LibTmux\Server::newSession()`](#libtmux-server-newsession) takes about 3,500 bytes of executable and arguments, and
[`\LibTmux\PaneTarget::splitHorizontal()`](#libtmux-panetarget-splithorizontal) about 3,300. [`\LibTmux\Server::startProgram()`](#libtmux-server-startprogram) takes about 1,400,
because its launcher travels in the same command. The call that starts a longer program throws `LengthException`, and
nothing is started.

Throws [`InvalidArgumentException`](https://www.php.net/class.invalidargumentexception). An argument contains a NUL byte, the executable is blank, or an
    executable without arguments contains an equals sign.

```php
/**
 * @param string $executable The program to run, as a name to find on `PATH` or a path.
 * @param string ...$arguments Each argument on its own, without shell quoting.
 */
```

[Declaring type](#libtmux-transport-program) · [`LibTmux\Transport\Program`](#libtmux-transport-program) · [Source](../src/Transport/Program.php#L33)

<a id="libtmux-transport-revoltrunner"></a>

### `LibTmux\Transport\RevoltRunner`

```php
final class RevoltRunner implements ScopedCommandRunner
```

Runs direct argv commands on the application's Revolt event loop.

[Source](../src/Transport/RevoltRunner.php#L12)

<a id="libtmux-transport-revoltrunner-construct"></a>

### `LibTmux\Transport\RevoltRunner::__construct`

```php
public function __construct()
```

Use the current Revolt driver. Throws [`UnsupportedFeature`](#libtmux-exception-unsupportedfeature) unless `revolt/event-loop` 1.x is installed.

[Declaring type](#libtmux-transport-revoltrunner) · [Source](../src/Transport/RevoltRunner.php#L20)

<a id="libtmux-transport-revoltrunner-requireexecutable"></a>

### `LibTmux\Transport\RevoltRunner::requireExecutable`

```php
public function requireExecutable(string $executable): void
```

Check that the executable exists and can be run, without starting it. Otherwise throw
[`EndpointUnavailable`](#libtmux-exception-endpointunavailable). A name without a slash is looked up on `PATH`.

[Declaring type](#libtmux-transport-revoltrunner) · [Source](../src/Transport/ResolvesExecutables.php#L16)

<a id="libtmux-transport-revoltrunner-run"></a>

### `LibTmux\Transport\RevoltRunner::run`

```php
public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult
```

Uses the contract of [`LibTmux\Transport\CommandRunner::run`](#libtmux-transport-commandrunner-run).

[Declaring type](#libtmux-transport-revoltrunner) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Transport\OutputPolicy`](#libtmux-transport-outputpolicy) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/Transport/RevoltRunner.php#L40)

<a id="libtmux-transport-shellcommand"></a>

### `LibTmux\Transport\ShellCommand`

```php
final readonly class ShellCommand
```

Shell source for tmux to run in a pane.

[Source](../src/Transport/ShellCommand.php#L10)

<a id="libtmux-transport-shellcommand-property-source"></a>

### `LibTmux\Transport\ShellCommand::$source`

```php
public string $source
```

The source that tmux gives to its `default-shell` with `-c`.

[Declaring type](#libtmux-transport-shellcommand) · [Source](../src/Transport/ShellCommand.php#L17)

<a id="libtmux-transport-shellcommand-construct"></a>

### `LibTmux\Transport\ShellCommand::__construct`

```php
public function __construct(public string $source)
```

Keep the source as written. Empty source or a NUL byte throws `InvalidArgumentException`.

```php
/**
 * @param string $source The source that tmux gives to its `default-shell` with `-c`.
 */
```

[Declaring type](#libtmux-transport-shellcommand) · [Source](../src/Transport/ShellCommand.php#L17)

<a id="libtmux-transport-symfonycommandrunner"></a>

### `LibTmux\Transport\SymfonyCommandRunner`

```php
final class SymfonyCommandRunner extends SyncCommandRunner
```

Legacy name for the synchronous runner.

Deprecated. Use SyncCommandRunner.

See [`SyncCommandRunner::run()`](#libtmux-transport-synccommandrunner-run).

[`LibTmux\Transport\SyncCommandRunner`](#libtmux-transport-synccommandrunner) · [Source](../src/Transport/SymfonyCommandRunner.php#L13)

<a id="libtmux-transport-symfonycommandrunner-construct"></a>

### `LibTmux\Transport\SymfonyCommandRunner::__construct`

```php
final public function __construct()
```

Create a runner. You can pass the same one to several servers.

[Declaring type](#libtmux-transport-symfonycommandrunner) · [Source](../src/Transport/SyncCommandRunner.php#L18)

<a id="libtmux-transport-symfonycommandrunner-requireexecutable"></a>

### `LibTmux\Transport\SymfonyCommandRunner::requireExecutable`

```php
public function requireExecutable(string $executable): void
```

Check that the executable exists and can be run, without starting it. Otherwise throw
[`EndpointUnavailable`](#libtmux-exception-endpointunavailable). A name without a slash is looked up on `PATH`.

[Declaring type](#libtmux-transport-symfonycommandrunner) · [Source](../src/Transport/ResolvesExecutables.php#L16)

<a id="libtmux-transport-symfonycommandrunner-run"></a>

### `LibTmux\Transport\SymfonyCommandRunner::run`

```php
public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult
```

Run one command and block until it ends. [`CommandRunner::run()`](#libtmux-transport-commandrunner-run) describes the arguments.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect the dispatch state when a child could not start or complete its reply.

[Declaring type](#libtmux-transport-symfonycommandrunner) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Transport\OutputPolicy`](#libtmux-transport-outputpolicy) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/Transport/SyncCommandRunner.php#L34)

<a id="libtmux-transport-synccommandrunner"></a>

### `LibTmux\Transport\SyncCommandRunner`

```php
class SyncCommandRunner implements ScopedCommandRunner
```

Runs direct argv commands synchronously. Native pipes drain separately from child exit.

[Source](../src/Transport/SyncCommandRunner.php#L10)

<a id="libtmux-transport-synccommandrunner-construct"></a>

### `LibTmux\Transport\SyncCommandRunner::__construct`

```php
final public function __construct()
```

Create a runner. You can pass the same one to several servers.

[Declaring type](#libtmux-transport-synccommandrunner) · [Source](../src/Transport/SyncCommandRunner.php#L18)

<a id="libtmux-transport-synccommandrunner-requireexecutable"></a>

### `LibTmux\Transport\SyncCommandRunner::requireExecutable`

```php
public function requireExecutable(string $executable): void
```

Check that the executable exists and can be run, without starting it. Otherwise throw
[`EndpointUnavailable`](#libtmux-exception-endpointunavailable). A name without a slash is looked up on `PATH`.

[Declaring type](#libtmux-transport-synccommandrunner) · [Source](../src/Transport/ResolvesExecutables.php#L16)

<a id="libtmux-transport-synccommandrunner-run"></a>

### `LibTmux\Transport\SyncCommandRunner::run`

```php
public function run(
        array $argv,
        Deadline $deadline,
        array $environment = [],
        string $stdin = '',
        ?callable $cancelled = null,
        OutputPolicy $output = new OutputPolicy(),
    ): CommandResult
```

Run one command and block until it ends. [`CommandRunner::run()`](#libtmux-transport-commandrunner-run) describes the arguments.

Throws [`TransportFailure`](#libtmux-exception-transportfailure). Inspect the dispatch state when a child could not start or complete its reply.

[Declaring type](#libtmux-transport-synccommandrunner) · [`LibTmux\Transport\Deadline`](#libtmux-transport-deadline) · [`LibTmux\Transport\OutputPolicy`](#libtmux-transport-outputpolicy) · [`LibTmux\Transport\CommandResult`](#libtmux-transport-commandresult) · [Source](../src/Transport/SyncCommandRunner.php#L34)
