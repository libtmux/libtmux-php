<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Exception\StaleReference;
use LibTmux\Format\Projection;
use LibTmux\Model\Client;
use LibTmux\Model\Pane;
use LibTmux\Model\Session;
use LibTmux\Model\Window;
use LibTmux\Model\WindowLink;
use LibTmux\Transport\Deadline;

/** @internal */
trait ReadsSnapshots
{
    /**
     * Read sessions, window links, physical panes and clients into one immutable observation.
     * Membership changes during listing cause up to three capture attempts within the same deadline.
     *
     * @param ?Deadline $deadline When the call must finish. Null allows five seconds.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @param bool $partial Return what was read when membership keeps changing, instead of throwing.
     * @param list<string> $omit Fields to leave out: `pane_dead_status`, `window_zoomed_flag` or `window_visible_layout`.
     *     Reading one that was left out throws `UnloadedField`.
     * @throws InvalidArgumentException `$omit` names a field that cannot be left out.
     * @throws \LibTmux\Exception\EndpointUnavailable No tmux server is running at the endpoint.
     * @throws \LibTmux\Exception\TransportFailure tmux did not answer, or the call was cancelled or ran out of time.
     * @throws IncompleteSnapshot Use partial: true to inspect {@link Snapshot::$diagnostics} and the observed rows after those attempts.
     * @throws \UnexpectedValueException A floating pane is open on a tmux 3.7 release. Close it, or use tmux 3.8.
     * @see Snapshot::panes()
     * @see Snapshot::paneRows()
     * @example ../examples/shared-links.php
     * @phpstan-impure
     */
    public function snapshot(
        ?Deadline $deadline = null,
        ?callable $cancelled = null,
        bool $partial = false,
        array $omit = [],
    ): Snapshot {
        foreach ($omit as $field) {
            if (!in_array($field, ['pane_dead_status', 'window_zoomed_flag', 'window_visible_layout'], true)) {
                throw new InvalidArgumentException("Cannot omit required or unknown field $field.");
            }
        }
        $deadline ??= Deadline::afterSeconds(5);
        $snapshot = null;
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $started = hrtime(true) / 1e9;
            $identity = $this->observeTargetDaemon($deadline, $cancelled, required: false);
            $projections = [
                'list-sessions' => new Projection([Session::class], $identity->release),
                'list-windows' => new Projection([WindowLink::class, Window::class], $identity->release, $omit),
                'list-panes' => new Projection([WindowLink::class, Pane::class], $identity->release, $omit, windowLayoutWitness: true),
                'list-clients' => new Projection([Client::class], $identity->release),
            ];
            $records = [];
            $diagnostics = [];
            try {
                foreach ($projections as $operation => $projection) {
                    if ($operation !== 'list-sessions' && ($records['list-sessions'] ?? null) === []) {
                        // Without a session tmux has no current target for its other list commands.
                        break;
                    }
                    $scope = in_array($operation, ['list-windows', 'list-panes'], true) ? ['-a'] : [];
                    $bytes = $this->listing([$operation, ...$scope, '-F', $projection->template()], $identity, $deadline, $cancelled);
                    $records[$operation] = $projection->decode($bytes);
                }
                if ($records['list-sessions'] === [] && $this->listing(['list-sessions', '-F', $projections['list-sessions']->template()], $identity, $deadline, $cancelled) !== '') {
                    $diagnostics[] = 'A session appeared during an empty capture.';
                }
                $final = $this->observeDaemon($deadline, $cancelled, $identity->lease);
                if ($identity->generation !== $final->generation || $identity->origin !== $final->origin) {
                    $diagnostics[] = 'The tmux generation changed during capture.';
                }
            } catch (StaleReference $changed) {
                $diagnostics[] = $changed->getMessage();
            } catch (CommandFailed $failure) {
                if (!self::isMissingListingTarget($failure)) {
                    throw $failure;
                }
                $diagnostics[] = 'The current session disappeared during capture.';
            }
            $snapshot = new Snapshot(
                $identity->origin,
                $identity->generation,
                $identity->release,
                $started,
                hrtime(true) / 1e9,
                array_map(static fn(Projection $projection): array => $projection->tokens, $projections),
                $records['list-sessions'] ?? [],
                $records['list-windows'] ?? [],
                $records['list-panes'] ?? [],
                $records['list-clients'] ?? [],
                $diagnostics,
                $identity->lease?->id,
            );
            if ($snapshot->complete()) {
                return $snapshot;
            }
            $deadline->check($cancelled);
        }
        if (!$partial) {
            throw new IncompleteSnapshot(implode(' ', array_slice($snapshot->diagnostics, 0, 5)));
        }

        return $snapshot;
    }
}
