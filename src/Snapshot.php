<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;
use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Client;
use LibTmux\Model\LayoutCell;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneRow;
use LibTmux\Model\Session;
use LibTmux\Model\SessionId;
use LibTmux\Model\Window;
use LibTmux\Model\WindowId;
use LibTmux\Model\WindowLink;
use LibTmux\Query\Selection;
use UnexpectedValueException;

/**
 * An immutable record of a server's sessions, windows, panes and clients, read together.
 *
 * @phpstan-type Row array<string, string|int|bool|null>
 */
final readonly class Snapshot
{
    /** @var array<string, Session> */
    private array $sessions;
    /** @var array<string, Window> */
    private array $windows;
    /** @var array<string, WindowLink> */
    private array $links;
    /** @var array<string, Pane> */
    private array $panes;
    /** @var list<PaneRow> */
    private array $rows;
    /** @var list<Client> */
    private array $clients;
    /**
     * The problems found in the capture, such as lists that disagree, one message each. Empty for a complete snapshot.
     *
     * @var list<string>
     */
    public array $diagnostics;
    /** @var array<string, list<string>> */
    private array $scopeDiagnostics;

    /**
     * @internal
     * @param string $origin A hash of how the server selected its socket. References from this snapshot carry it.
     * @param string $generation Identifies the tmux daemon that was read. A replacement daemon has another value.
     * @param string $release The version of the tmux daemon, such as `3.8`.
     * @param float $captureStart When the capture began, in seconds of the monotonic clock. It is not a time of day.
     * @param float $captureEnd When the capture ended, in seconds of the same clock as `captureStart`.
     * @param array<string, list<string>> $projection The tmux formats that each list command reads, keyed by command,
     *     such as `list-panes`.
     * @param list<Row> $sessionRows
     * @param list<Row> $linkRows
     * @param list<Row> $paneRows
     * @param list<Row> $clientRows
     * @param list<string> $diagnostics
     * @param ?string $leaseId Identifies the pinned socket, or null when it could not be pinned. Without it, a server
     *     refuses the references from this snapshot.
     */
    public function __construct(
        public string $origin,
        public string $generation,
        public string $release,
        public float $captureStart,
        public float $captureEnd,
        public array $projection,
        array $sessionRows,
        array $linkRows,
        array $paneRows,
        array $clientRows,
        array $diagnostics = [],
        public ?string $leaseId = null,
    ) {
        $sessions = $windows = $links = $panes = $rows = $clients = [];
        $sessionCounts = $windowCounts = $physicalRows = $occurrences = $layoutWitnesses = [];
        $scopes = [Session::class, WindowLink::class, Window::class, Pane::class, PaneRow::class, Client::class];
        $scopeDiagnostics = array_fill_keys($scopes, $diagnostics);
        $report = static function (string $issue, string ...$affected) use (&$diagnostics, &$scopeDiagnostics): void {
            $diagnostics[] = $issue;
            foreach ($affected as $scope) {
                $scopeDiagnostics[$scope][] = $issue;
            }
        };
        foreach ($sessionRows as $row) {
            $session = new Session($this, $row);
            $id = $session->id->value;
            if (isset($sessions[$id])) {
                $report("Duplicate session $id.", Session::class, WindowLink::class, PaneRow::class);
                continue;
            }
            $sessions[$id] = $session;
        }
        foreach ($linkRows as $row) {
            $link = new WindowLink($this, $row);
            $sid = $link->sessionId->value;
            $wid = $link->windowId->value;
            $key = $sid . ':' . $link->index;
            if (isset($links[$key])) {
                $report("Duplicate window link $key.", WindowLink::class, Window::class, Pane::class, PaneRow::class);
                continue;
            }
            $links[$key] = $link;
            $sessionCounts[$sid] = ($sessionCounts[$sid] ?? 0) + 1;
            if (!isset($sessions[$sid])) {
                $report("Window link $key lacks its session.", Session::class, WindowLink::class, PaneRow::class);
            }
            $data = array_intersect_key($row, Catalogue::fields(Window::class));
            if (!isset($windows[$wid])) {
                $windows[$wid] = new Window($this, $data);
                $physicalRows[$wid] = $data;
            } elseif ($physicalRows[$wid] !== $data) {
                $report("Conflicting observations for window $wid.", Window::class, Pane::class, PaneRow::class);
            }
        }
        foreach ($paneRows as $row) {
            $data = array_intersect_key($row, Catalogue::fields(Pane::class));
            $id = $data['pane_id'] ?? null;
            if (!is_string($id) || !isset($row['session_id'], $row['window_index']) || !is_string($row['session_id']) || !is_int($row['window_index'])) {
                throw new UnexpectedValueException('Missing pane row identity or link context.');
            }
            if (!isset($panes[$id])) {
                $panes[$id] = new Pane($this, $data);
                $physicalRows[$id] = $data;
            } elseif ($physicalRows[$id] !== $data) {
                $report("Conflicting observations for pane $id.", Pane::class, PaneRow::class);
            }
            $key = $row['session_id'] . ':' . $row['window_index'];
            $pane = $panes[$id];
            $wid = $pane->windowId->value;
            $windowCounts[$wid][$id] = true;
            if (!isset($links[$key]) || $links[$key]->windowId->value !== $wid) {
                $report("Pane $id lacks its observed window link $key.", WindowLink::class, Window::class, Pane::class, PaneRow::class);
                continue;
            }
            if (($row['window_active'] ?? null) !== $links[$key]->active) {
                $report("Window link $key changed activity during capture.", WindowLink::class, PaneRow::class);
            }
            if (isset($row['window_layout']) && $row['window_layout'] !== '') {
                $layoutWitnesses[$key] = true;
                if ($row['window_layout'] !== $windows[$wid]->layout->raw) {
                    $report("Window $wid layout changed during capture.", Window::class, Pane::class, PaneRow::class);
                }
            }
            if (isset($occurrences[$key][$id])) {
                $report("Duplicate pane $id on window link $key.", Pane::class, PaneRow::class);
            }
            $occurrences[$key][$id] = true;
            $rows[] = new PaneRow($links[$key], $pane);
        }
        foreach ($sessions as $sid => $session) {
            if (($sessionCounts[$sid] ?? 0) !== $session->value('session_windows')) {
                $report("Incomplete window links for session $sid.", WindowLink::class, Window::class, Pane::class, PaneRow::class);
            }
        }
        foreach ($windows as $wid => $window) {
            $members = [];
            self::collectLayoutPanes($window->layout->root, $members);
            $listed = $windowCounts[$wid] ?? [];
            if (count($members) !== count($listed) || array_diff_key($members, $listed) !== []) {
                $report("Window $wid layout and pane listing identify different members.", Window::class, Pane::class, PaneRow::class);
            }
        }
        $expectLayoutWitness = in_array('window_layout', $projection['list-panes'] ?? [], true);
        foreach ($links as $key => $link) {
            $wid = $link->windowId->value;
            if ($expectLayoutWitness && !isset($layoutWitnesses[$key])) {
                $report("Missing layout for pane rows on window link $key.", Window::class, Pane::class, PaneRow::class);
            }
            if (count($occurrences[$key] ?? []) !== $windows[$wid]->value('window_panes')
                || count($windowCounts[$wid] ?? []) !== $windows[$wid]->value('window_panes')) {
                $report("Incomplete pane membership for window link $key.", Pane::class, PaneRow::class);
            }
        }
        $clientKeys = [];
        foreach ($clientRows as $row) {
            $client = new Client($this, $row);
            $key = serialize([$client->pid, $client->created, $client->name, $client->tty]);
            if (isset($clientKeys[$key])) {
                $report("Duplicate observation for client PID $client->pid.", Client::class);
                continue;
            }
            $clientKeys[$key] = true;
            if ($client->sessionId !== null && !isset($sessions[$client->sessionId->value])) {
                $report("Client PID $client->pid lacks its observed session.", Client::class, Session::class);
            }
            $clients[] = $client;
        }
        $this->sessions = $sessions;
        $this->windows = $windows;
        $this->links = $links;
        $this->panes = $panes;
        $this->rows = $rows;
        $this->clients = $clients;
        $this->diagnostics = array_values(array_unique($diagnostics));
        $this->scopeDiagnostics = $scopeDiagnostics;
    }

    /** @param array<string, true> $members */
    private static function collectLayoutPanes(LayoutCell $cell, array &$members): void
    {
        if ($cell->paneId !== null) {
            $members[$cell->paneId->value] = true;
        }
        foreach ($cell->children as $child) {
            self::collectLayoutPanes($child, $members);
        }
    }

    /**
     * Check the whole observation or the membership of one model.
     *
     * @param class-string|null $scope Observation model, or PaneRow for contextual membership.
     */
    public function complete(?string $scope = null): bool
    {
        return $this->issues($scope) === [];
    }

    /**
     * Require consistent membership before depending on a count or absence.
     *
     * @param class-string|null $scope The kind of object to check, or null for the whole snapshot.
     * @throws IncompleteSnapshot Inspect {@link self::$diagnostics} or take a fresh snapshot.
     */
    public function requireComplete(?string $scope = null): void
    {
        $issues = $this->issues($scope);
        if ($issues !== []) {
            throw new IncompleteSnapshot(implode(' ', array_slice($issues, 0, 5)));
        }
    }

    /**
     * @param class-string|null $scope
     * @return list<string>
     */
    private function issues(?string $scope): array
    {
        return $scope === null ? $this->diagnostics : ($this->scopeDiagnostics[$scope] ?? throw new InvalidArgumentException("Unknown snapshot scope $scope."));
    }

    /**
     * Select sessions from this snapshot.
     *
     * @return Selection<Session>
     * @throws IncompleteSnapshot Use {@link self::observedSessions()} to inspect the captured rows when membership is incomplete.
     */
    public function sessions(): Selection
    {
        $this->requireComplete(Session::class);

        return $this->observedSessions();
    }

    /**
     * Read captured sessions even when the membership check failed.
     *
     * @return Selection<Session>
     * @see self::complete()
     */
    public function observedSessions(): Selection
    {
        return new Selection(Session::class, $this->sessions);
    }

    /**
     * Select distinct physical windows from this snapshot.
     *
     * @return Selection<Window>
     * @throws IncompleteSnapshot Use {@link self::observedWindows()} to inspect the captured rows when membership is incomplete.
     */
    public function windows(): Selection
    {
        $this->requireComplete(Window::class);

        return $this->observedWindows();
    }

    /**
     * Read captured distinct physical windows even when the membership check failed.
     *
     * @return Selection<Window>
     * @see self::complete()
     */
    public function observedWindows(): Selection
    {
        return new Selection(Window::class, $this->windows);
    }

    /**
     * Select window occurrences, retaining their session and index from this snapshot.
     *
     * @return Selection<WindowLink>
     * @throws IncompleteSnapshot Use {@link self::observedWindowLinks()} to inspect the captured rows when membership is incomplete.
     */
    public function windowLinks(): Selection
    {
        $this->requireComplete(WindowLink::class);

        return $this->observedWindowLinks();
    }

    /**
     * Read captured window occurrences, retaining their session and index even when the membership check failed.
     *
     * @return Selection<WindowLink>
     * @see self::complete()
     */
    public function observedWindowLinks(): Selection
    {
        return new Selection(WindowLink::class, $this->links);
    }

    /**
     * Select distinct physical panes in first-observed order from this snapshot.
     *
     * @return Selection<Pane>
     * @throws IncompleteSnapshot Use {@link self::observedPanes()} to inspect the captured rows when membership is incomplete.
     */
    public function panes(): Selection
    {
        $this->requireComplete(Pane::class);

        return $this->observedPanes();
    }

    /**
     * Read captured distinct physical panes in first-observed order even when the membership check failed.
     *
     * @return Selection<Pane>
     * @see self::complete()
     */
    public function observedPanes(): Selection
    {
        return new Selection(Pane::class, $this->panes);
    }

    /**
     * Select pane occurrences on each session's window links from this snapshot.
     *
     * @return Selection<PaneRow>
     * @throws IncompleteSnapshot Use {@link self::observedPaneRows()} to inspect the captured rows when membership is incomplete.
     */
    public function paneRows(): Selection
    {
        $this->requireComplete(PaneRow::class);

        return $this->observedPaneRows();
    }

    /**
     * Read captured pane occurrences on each session's window links even when the membership check failed.
     *
     * @return Selection<PaneRow>
     * @see self::complete()
     */
    public function observedPaneRows(): Selection
    {
        return new Selection(PaneRow::class, $this->rows);
    }

    /**
     * Select connected client observations from this snapshot.
     *
     * @return Selection<Client>
     * @throws IncompleteSnapshot Use {@link self::observedClients()} to inspect the captured rows when membership is incomplete.
     */
    public function clients(): Selection
    {
        $this->requireComplete(Client::class);

        return $this->observedClients();
    }

    /**
     * Read captured connected client observations even when the membership check failed.
     *
     * @return Selection<Client>
     * @see self::complete()
     */
    public function observedClients(): Selection
    {
        return new Selection(Client::class, $this->clients);
    }

    /**
     * Look up a physical window by ID in this snapshot.
     *
     * @param WindowId $id The ID to find.
     * @throws IncompleteSnapshot The window scope is incomplete or this snapshot has no such window.
     */
    public function windowById(WindowId $id): Window
    {
        $this->requireComplete(Window::class);

        return $this->windows[$id->value] ?? throw new IncompleteSnapshot("Missing window $id.");
    }

    /**
     * Look up a session by ID in this snapshot.
     *
     * @param SessionId $id The ID to find.
     * @throws IncompleteSnapshot The session scope is incomplete or this snapshot has no such session.
     */
    public function sessionById(SessionId $id): Session
    {
        $this->requireComplete(Session::class);

        return $this->sessions[$id->value] ?? throw new IncompleteSnapshot("Missing session $id.");
    }
}
