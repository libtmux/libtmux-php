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
use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;
use LibTmux\Model\SessionId;
use LibTmux\Model\WindowId;
use LibTmux\Transport\CommandEncoding;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\Program;
use LibTmux\Transport\RawCommand;
use LibTmux\Transport\ShellCommand;

/** @internal */
trait PerformsActions
{
    /** @param (callable(): bool)|null $cancelled */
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
        $identity = $this->observeDaemon($deadline, $cancelled);
        $arguments = $program instanceof Program ? $program->arguments : ($program === null ? [] : [$program->source]);
        $command = ['new-session', '-d', '-P', '-F', '#{session_id}/#{pane_id}', '-s', CommandEncoding::formatLiteral($name), '--', ...$arguments];
        $reply = $this->guardedCommand($command, $identity, $deadline, $cancelled);
        if (preg_match('/\A(\$(?:0|[1-9][0-9]*))\/(%(?:0|[1-9][0-9]*))\n\z/', $reply->stdout, $ids) !== 1) {
            throw new TransportFailure('The daemon created a session without an attributable receipt.', DispatchState::Started);
        }
        $ref = new PaneRef(new PaneId($ids[2]), $identity->origin, $identity->generation);

        return new SessionTarget(new SessionId($ids[1]), $this->pane($ref));
    }

    /** @param (callable(): bool)|null $cancelled */
    public function linkWindow(WindowId $window, SessionId $session, int $index, ?Deadline $deadline = null, ?callable $cancelled = null): void
    {
        if ($index < 0) {
            throw new InvalidArgumentException('Window index must be nonnegative.');
        }
        $deadline ??= Deadline::afterSeconds(5);
        $identity = $this->observeDaemon($deadline, $cancelled);
        $this->guardedCommand(['link-window', '-d', '-s', $window->value, '-t', $session->value . ':' . $index], $identity, $deadline, $cancelled);
    }

    /**
     * Execute independently acknowledged managed commands in order.
     * @param list<list<string>> $commands
     * @param (callable(): bool)|null $cancelled
     * @return list<BatchItem>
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

    public function watchOutput(): never
    {
        throw new UnsupportedFeature('Ordered output requires a control engine. This package provides capture polling.');
    }
}
