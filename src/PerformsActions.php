<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\TimedOut;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Exception\WrongOrigin;
use LibTmux\Model\PaneId;
use LibTmux\Model\Session;
use LibTmux\Model\SessionId;
use LibTmux\Model\SessionRef;
use LibTmux\Model\Window;
use LibTmux\Model\WindowId;
use LibTmux\Model\WindowRef;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\ControlConnection;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Program;
use LibTmux\Transport\RawCommand;
use LibTmux\Transport\ShellCommand;

/** @internal */
trait PerformsActions
{
    /**
     * Create a detached session and return the session ID and first pane reported by tmux.
     *
     * @param string $name The name of the new session.
     * @param Program|ShellCommand|null $program What the pane runs. Null starts the default shell.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws InvalidArgumentException The name is empty or contains a NUL byte.
     * @throws \LengthException The program is too long for one tmux command, at about 3,500 bytes of executable and arguments. Nothing was created.
     * @throws TransportFailure A lost creation reply can leave a session running. Inspect the server before repeating the request.
     * @see https://libtmux.org/tmux/latest/manual/new-session/
     * @phpstan-impure
     */
    public function newSession(
        string $name,
        Program|ShellCommand|null $program = null,
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
    ): SessionTarget {
        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException('Provide a nonempty session name without NUL bytes.');
        }
        $deadline ??= Deadline::afterSeconds(5);
        $identity = $this->observeTargetDaemon($deadline, $cancelled);
        $arguments = $program instanceof Program ? $program->arguments : ($program === null ? [] : [$program->source]);
        $command = ['new-session', '-d', '-P', '-F', '#{session_id}/#{pane_id}', '-s', CommandEncoding::formatLiteral($name), '--', ...$arguments];
        $reply = $this->guardedCommand($command, $identity, $deadline, $cancelled);
        if (preg_match('/\A(\$(?:0|[1-9][0-9]*))\/(%(?:0|[1-9][0-9]*))\n\z/', $reply->stdout, $ids) !== 1) {
            throw new TransportFailure('The daemon created a session without an attributable receipt.', DispatchState::Started);
        }
        $ref = $identity->paneRef(new PaneId($ids[2]));

        return new SessionTarget(new SessionId($ids[1]), $this->pane($ref));
    }

    /**
     * Link a window by ID at a nonnegative index in the destination session.
     *
     * @param WindowId $window The window to link.
     * @param SessionId $session The session that gets the link.
     * @param int $index A free index in that session.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws InvalidArgumentException The index is negative.
     * @throws CommandFailed Inspect the diagnostics for a missing target or an occupied index.
     * @throws TransportFailure Inspect {@link TransportFailure::$dispatch} before trying again. The link may already exist.
     * @see https://libtmux.org/tmux/latest/manual/link-window/
     * @see self::linkObservedWindow()
     * @example ../examples/shared-links.php
     * @phpstan-impure
     */
    public function linkWindow(WindowId $window, SessionId $session, int $index, ?Deadline $deadline = null, ?callable $cancelled = null): void
    {
        $arguments = self::windowLinkArguments($window, $session, $index);
        $deadline ??= Deadline::afterSeconds(5);
        $identity = $this->observeDaemon($deadline, $cancelled);
        $this->guardedCommand($arguments, $identity, $deadline, $cancelled);
    }

    /**
     * Link an observed window at a nonnegative index in an observed session.
     *
     * Take both references from the server's current generation and socket lease.
     * The active window stays selected. Grouped sessions share the new link.
     *
     * @param WindowRef $window The `ref` of the window to link.
     * @param SessionRef $session The `ref` of the session that gets the link.
     * @param int $index A free index in that session.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws InvalidArgumentException The index is negative.
     * @throws WrongOrigin Use the server on which both targets were observed.
     * @throws StaleReference Take a fresh snapshot and select the intended targets again.
     * @throws UnverifiableTarget Connect to the actual socket in a trusted directory and observe both targets there.
     * @throws CommandFailed Inspect the diagnostics for a missing target or an occupied index.
     * @throws TransportFailure Inspect {@link TransportFailure::$dispatch} before trying again. The link may already exist.
     * @see Window::$ref
     * @see Session::$ref
     * @see https://libtmux.org/tmux/latest/manual/link-window/
     * @example ../examples/shared-links.php
     * @phpstan-impure
     */
    public function linkObservedWindow(WindowRef $window, SessionRef $session, int $index, ?Deadline $deadline = null, ?callable $cancelled = null): void
    {
        $arguments = self::windowLinkArguments($window->id, $session->id, $index);
        $deadline ??= Deadline::afterSeconds(5);
        $identity = $this->observeWindowLink($window, $session, $deadline, $cancelled);
        $this->guardedCommand($arguments, $identity, $deadline, $cancelled);
    }

    /** @return non-empty-list<string> */
    private static function windowLinkArguments(WindowId $window, SessionId $session, int $index): array
    {
        if ($index < 0) {
            throw new InvalidArgumentException('Window index must be nonnegative.');
        }

        return ['link-window', '-d', '-s', $window->value, '-t', $session->value . ':' . $index];
    }

    /**
     * Execute independently acknowledged managed commands in order.
     * A stopped batch leaves the remaining items unstarted. Inspect the state of each item before replaying effects.
     * Every item is unstarted when the first contact with tmux times out or is cancelled. Any other failure there throws.
     *
     * @param list<list<string>> $commands The commands in order, each written as {@link self::raw()} takes it.
     * @param ?Deadline $deadline When the whole batch must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @return list<BatchItem>
     * @example ../examples/batch.php
     * @phpstan-impure
     */
    public function batch(array $commands, ?Deadline $deadline = null, ?callable $cancelled = null): array
    {
        $prepared = array_map(RawCommand::validate(...), $commands);
        if ($prepared === []) {
            return [];
        }
        $deadline ??= Deadline::afterSeconds(5);
        try {
            $identity = $this->observeDaemon($deadline, $cancelled);
        } catch (Cancelled|TimedOut $failure) {
            return array_fill(0, count($prepared), new BatchItem(BatchState::Unstarted, error: $failure));
        }
        foreach ($prepared as $command) {
            $this->prepareCommand($command, $identity);
        }
        $items = [];
        $stopped = false;
        foreach ($prepared as $command) {
            if ($stopped) {
                $items[] = new BatchItem(BatchState::Unstarted);
                continue;
            }
            try {
                $items[] = new BatchItem(BatchState::Completed, $this->guardedCommand($command, $identity, $deadline, $cancelled));
            } catch (CommandFailed|StaleReference|TargetGone $error) {
                $items[] = new BatchItem(BatchState::Failed, error: $error);
                $stopped = true;
            } catch (TransportFailure $error) {
                $state = $error->dispatch === DispatchState::NotStarted ? BatchState::Unstarted : BatchState::Unknown;
                $items[] = new BatchItem($state, error: $error);
                $stopped = true;
            }
        }

        return $items;
    }

    /**
     * Observe output from the physical panes in a captured session. Install revolt/event-loop and select RevoltRunner.
     *
     * Pane membership is fixed when the subscriber opens. See {@see OutputSubscription subscription limits}
     * and {@see \LibTmux\Exception\OutputLost::$reason loss reasons and recovery}.
     *
     * @param ?Session $session A session from a snapshot of this server. Null throws `UnsupportedFeature`.
     * @param ?Deadline $deadline When the subscription must be open. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws UnsupportedFeature Select a qualified matching tmux client and daemon.
     * @throws \LibTmux\Exception\OutputLimitExceeded The subscriber count or frozen pane membership exceeds its allowance.
     * @throws \LibTmux\Exception\OutputLost The attach stream or final client identity could not be verified.
     * @throws TransportFailure The session changed after the snapshot, or tmux did not answer.
     * @example ../examples/watch-output.php
     * @see https://github.com/libtmux/libtmux-php/blob/master/capabilities.json
     * @see OutputSubscription::next()
     */
    public function watchOutput(?Session $session = null, ?Deadline $deadline = null, ?callable $cancelled = null): OutputSubscription
    {
        if ($session === null || $this->processes->driver === null) {
            throw new UnsupportedFeature('Pane output requires an observed session and RevoltRunner.');
        }
        $this->requireOpen();
        $deadline ??= Deadline::afterSeconds(5);
        $this->processes->check($deadline, $cancelled);
        $subscription = new OutputSubscription($this->processes, $session);
        try {
            $identity = $this->observeReference($session->ref, $deadline, $cancelled);
            $key = $session->ref->leaseId . '/' . $identity->generation . '/' . $session->id->value;
            ($this->observers[$key] ?? null)?->finishIfClosed();
            $this->requireOpen();
            $handle = \WeakReference::create($this);
            $connection = $this->observers[$key] ??= new ControlConnection(
                $this->endpoint,
                $this->runner,
                $this->processes,
                $identity,
                $session->id,
                static function (ControlConnection $finished) use ($key, $handle): void {
                    $server = $handle->get();
                    if ($server !== null && ($server->observers[$key] ?? null) === $finished) {
                        unset($server->observers[$key]);
                    }
                },
            );
            $connection->subscribe($subscription, $deadline, $cancelled);

            return $subscription;
        } catch (\Throwable $failure) {
            try {
                $subscription->close();
            } finally {
                throw $failure;
            }
        }
    }
}
