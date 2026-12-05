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
use LibTmux\Transport\Program;
use LibTmux\Transport\ShellCommand;

/** A pane selected for an explicit operation on a server. */
final readonly class PaneTarget
{
    public PaneId $id;

    /**
     * @internal
     * @param Closure(non-empty-list<string>, Deadline, (callable(): bool)|null): ActionReply $dispatch
     * @param Closure(PaneRef): self $bind
     */
    public function __construct(
        public PaneId|PaneRef $target,
        private Closure $dispatch,
        private Closure $bind,
    ) {
        $this->id = $target instanceof PaneRef ? $target->id : $target;
    }

    /** @param (callable(): bool)|null $cancelled */
    public function capture(bool $joinWrapped = false, ?Deadline $deadline = null, ?callable $cancelled = null): string
    {
        $options = $joinWrapped ? ['-J'] : [];

        return ($this->dispatch)(['capture-pane', '-p', ...$options, '-t', $this->id->value], $deadline ?? Deadline::afterSeconds(5), $cancelled)->result->stdout;
    }

    /** @param (callable(): bool)|null $cancelled */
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
     * @param Key|array<array-key, Key> $keys
     * @param (callable(): bool)|null $cancelled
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

    /** @param (callable(): bool)|null $cancelled */
    public function splitHorizontal(Program|ShellCommand|null $program = null, ?int $percent = null, ?Deadline $deadline = null, ?callable $cancelled = null): self
    {
        if ($percent !== null && ($percent < 1 || $percent > 99)) {
            throw new InvalidArgumentException('Split percentage must be between 1 and 99.');
        }
        $size = $percent === null ? [] : ['-p', (string) $percent];
        $arguments = $program instanceof Program ? $program->arguments : ($program === null ? [] : [$program->source]);
        $argv = ['split-window', '-d', '-h', '-P', '-F', '#{pane_id}', ...$size, '-t', $this->id->value, '--', ...$arguments];
        $reply = ($this->dispatch)($argv, $deadline ?? Deadline::afterSeconds(5), $cancelled);
        if (preg_match('/\A(%(?:0|[1-9][0-9]*))\n\z/', $reply->result->stdout, $match) !== 1) {
            throw new TransportFailure('The split returned no attributable pane ID.', DispatchState::Started);
        }

        return ($this->bind)(new PaneRef(new PaneId($match[1]), $reply->identity->origin, $reply->identity->generation));
    }

    /** @param (callable(): bool)|null $cancelled */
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
            $deadline->check($cancelled);
            usleep((int) min(10_000, $deadline->remainingSeconds() * 1_000_000));
        } while (true);
    }
}
