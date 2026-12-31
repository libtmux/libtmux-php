<?php

declare(strict_types=1);

namespace LibTmux;

use Closure;
use InvalidArgumentException;
use LengthException;
use LibTmux\Exception\PaneDied;
use LibTmux\Exception\TransportFailure;
use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;
use LibTmux\Transport\ActionReply;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Key;
use LibTmux\Transport\ProcessScope;
use LibTmux\Transport\Program;
use LibTmux\Transport\ShellCommand;

/** A pane selected for an explicit operation on a server. */
final readonly class PaneTarget
{
    /** The ID of the pane. */
    public PaneId $id;

    /**
     * @internal
     * @param PaneId|PaneRef $target The ID or observed reference that selects the pane. A reference is checked before
     *     each operation.
     * @param Closure(non-empty-list<string>, Deadline, (callable(): bool)|null, bool=): ActionReply $dispatch
     * @param Closure(PaneRef): self $bind
     */
    public function __construct(
        public PaneId|PaneRef $target,
        private Closure $dispatch,
        private Closure $bind,
        private ProcessScope $processes = new ProcessScope(),
    ) {
        $this->id = $target instanceof PaneRef ? $target->id : $target;
    }

    /**
     * Read the visible pane screen as bytes. Set joinWrapped to join physical rows wrapped by tmux.
     *
     * @param bool $joinWrapped Join the rows that tmux wrapped into one line.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws \LibTmux\Exception\TargetGone Select a surviving pane in a fresh snapshot.
     * @throws \LibTmux\Exception\StaleReference Take a new snapshot on the handle and select the intended pane again.
     * @throws \LibTmux\Exception\UnverifiableTarget Open the actual socket in a trusted directory and observe the pane there.
     * @example ../examples/recover-reference.php
     * @throws TransportFailure Check the endpoint and dispatch state when the target cannot be verified.
     * @see https://libtmux.org/tmux/latest/manual/capture-pane/
     * @example ../examples/split-and-capture.php
     * @phpstan-impure
     */
    public function capture(bool $joinWrapped = false, ?Deadline $deadline = null, ?callable $cancelled = null): string
    {
        $options = $joinWrapped ? ['-J'] : [];

        return ($this->dispatch)(['capture-pane', '-p', ...$options, '-t', $this->id->value], $deadline ?? Deadline::afterSeconds(5), $cancelled)->result->stdout;
    }

    /**
     * Send up to 1024 literal bytes as hexadecimal key values. An empty string sends nothing.
     *
     * @param string $bytes The text to type.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws LengthException The text is longer than 1024 bytes. Send it in parts.
     * @throws PaneDied The pane belongs to a retained program that has exited.
     * @throws \LibTmux\Exception\TargetGone Select a surviving pane in a fresh snapshot.
     * @throws \LibTmux\Exception\StaleReference Take a new snapshot on the handle and select the intended pane again.
     * @throws \LibTmux\Exception\UnverifiableTarget Open the actual socket in a trusted directory and observe the pane there.
     * @throws TransportFailure Inspect {@link TransportFailure::$dispatch} before sending again. The pane may already have the input.
     * @see https://libtmux.org/tmux/latest/manual/send-keys/
     * @phpstan-impure
     */
    public function sendText(string $bytes, ?Deadline $deadline = null, ?callable $cancelled = null): void
    {
        if (strlen($bytes) > 1024) {
            throw new LengthException('A literal pane input accepts up to 1024 bytes per operation.');
        }
        $deadline ??= Deadline::afterSeconds(5);
        $deadline->check($cancelled);
        if ($bytes === '') {
            return;
        }
        $hex = str_split(bin2hex($bytes), 2);
        ($this->dispatch)(['send-keys', '-H', '-t', $this->id->value, '--', ...$hex], $deadline, $cancelled);
    }

    /**
     * Send one named key or a nonempty sequence in order.
     *
     * @param Key|array<array-key, Key> $keys One key, or several in the order to press them.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws InvalidArgumentException The list of keys is empty.
     * @throws PaneDied The pane belongs to a retained program that has exited.
     * @throws \LibTmux\Exception\TargetGone Select a surviving pane in a fresh snapshot.
     * @throws \LibTmux\Exception\StaleReference Take a new snapshot on the handle and select the intended pane again.
     * @throws \LibTmux\Exception\UnverifiableTarget Open the actual socket in a trusted directory and observe the pane there.
     * @throws TransportFailure Inspect {@link TransportFailure::$dispatch} before sending again. The pane may already have the input.
     * @see https://libtmux.org/tmux/latest/manual/send-keys/
     * @phpstan-impure
     */
    public function sendKeys(Key|array $keys, ?Deadline $deadline = null, ?callable $cancelled = null): void
    {
        $values = $keys instanceof Key ? [$keys] : $keys;
        if ($values === []) {
            throw new InvalidArgumentException('Choose at least one key.');
        }
        $names = array_map(static fn(Key $key): string => $key->value, array_values($values));
        ($this->dispatch)(['send-keys', '-t', $this->id->value, '--', ...$names], $deadline ?? Deadline::afterSeconds(5), $cancelled);
    }

    /**
     * Split the pane side by side and return the new pane target. Supply a percentage from 1 through 99.
     *
     * @param Program|ShellCommand|null $program What the new pane runs. Null starts the default shell.
     * @param ?int $percent The width of the new pane, from 1 to 99 percent. Null lets tmux decide.
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws InvalidArgumentException The percentage is not from 1 to 99.
     * @throws LengthException The program is too long for one tmux command, at about 3,300 bytes of executable and arguments. Nothing was created.
     * @throws TransportFailure If dispatch started and the reply lacks a pane ID, inspect the server before repeating the split.
     * @see https://libtmux.org/tmux/latest/manual/split-window/
     * @example ../examples/split-and-capture.php
     * @phpstan-impure
     */
    public function splitHorizontal(Program|ShellCommand|null $program = null, ?int $percent = null, ?Deadline $deadline = null, ?callable $cancelled = null): self
    {
        if ($percent !== null && ($percent < 1 || $percent > 99)) {
            throw new InvalidArgumentException('Split percentage must be between 1 and 99.');
        }
        $size = $percent === null ? [] : ['-p', (string) $percent];
        $arguments = $program instanceof Program ? $program->arguments : ($program === null ? [] : [$program->source]);
        $argv = ['split-window', '-d', '-h', '-P', '-F', '#{pane_id}', ...$size, '-t', $this->id->value, '--', ...$arguments];
        $reply = ($this->dispatch)($argv, $deadline ?? Deadline::afterSeconds(5), $cancelled, true);
        if (preg_match('/\A(%(?:0|[1-9][0-9]*))\n\z/', $reply->result->stdout, $match) !== 1) {
            throw new TransportFailure('The split returned no attributable pane ID.', DispatchState::Started);
        }

        return ($this->bind)($reply->identity->paneRef(new PaneId($match[1])));
    }

    /**
     * Poll the visible screen for a nonempty byte substring and return the matching joined screen. Echoed input also appears on that screen.
     *
     * @param string $text The bytes to look for. An empty string throws `InvalidArgumentException`.
     * @param Deadline $deadline When to stop waiting.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws PaneDied A retained pane exited before a match. Inspect its final screen with {@link self::capture()}.
     * @throws \LibTmux\Exception\TimedOut The deadline expired before a match. Inspect the screen or retry with a new deadline.
     * @throws TransportFailure tmux did not answer, or the pane can no longer be read.
     * @see self::capture()
     * @example ../examples/split-and-capture.php
     * @phpstan-impure
     */
    public function waitForText(string $text, Deadline $deadline, ?callable $cancelled = null): string
    {
        if ($text === '') {
            throw new InvalidArgumentException('Provide nonempty screen text.');
        }
        do {
            $screen = $this->capture(joinWrapped: true, deadline: $deadline, cancelled: $cancelled);
            if (str_contains($screen, $text)) {
                return $screen;
            }
            $reply = ($this->dispatch)(['display-message', '-p', '-t', $this->id->value, '#{pane_dead}'], $deadline, $cancelled);
            if ($reply->result->stdout !== "0\n") {
                throw new PaneDied('The pane died before the screen wait completed.');
            }
            $this->processes->check($deadline, $cancelled);
            $this->processes->delay(min(0.01, $deadline->remainingSeconds()));
        } while (true);
    }
}
