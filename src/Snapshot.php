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

/** @phpstan-type Row array<string, string|int|bool|null> */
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
    /** @var list<string> */
    public array $diagnostics;
    /** @var array<string, list<string>> */
    private array $scopeDiagnostics;

    /**
     * @internal
     * @param array<string, list<string>> $projection
     * @param list<Row> $sessionRows
     * @param list<Row> $linkRows
     * @param list<Row> $paneRows
     * @param list<Row> $clientRows
     * @param list<string> $diagnostics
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

    /** @param class-string|null $scope Observation model, or PaneRow for contextual membership. */
    public function complete(?string $scope = null): bool
    {
        return $this->issues($scope) === [];
    }

    /** @param class-string|null $scope */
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

    /** @return Selection<Session> */
    public function sessions(): Selection
    {
        $this->requireComplete(Session::class);

        return $this->observedSessions();
    }

    /** @return Selection<Session> */
    public function observedSessions(): Selection
    {
        return new Selection(Session::class, $this->sessions);
    }

    /** @return Selection<Window> */
    public function windows(): Selection
    {
        $this->requireComplete(Window::class);

        return $this->observedWindows();
    }

    /** @return Selection<Window> */
    public function observedWindows(): Selection
    {
        return new Selection(Window::class, $this->windows);
    }

    /** @return Selection<WindowLink> */
    public function windowLinks(): Selection
    {
        $this->requireComplete(WindowLink::class);

        return $this->observedWindowLinks();
    }

    /** @return Selection<WindowLink> */
    public function observedWindowLinks(): Selection
    {
        return new Selection(WindowLink::class, $this->links);
    }

    /** @return Selection<Pane> */
    public function panes(): Selection
    {
        $this->requireComplete(Pane::class);

        return $this->observedPanes();
    }

    /** @return Selection<Pane> */
    public function observedPanes(): Selection
    {
        return new Selection(Pane::class, $this->panes);
    }

    /** @return Selection<PaneRow> */
    public function paneRows(): Selection
    {
        $this->requireComplete(PaneRow::class);

        return $this->observedPaneRows();
    }

    /** @return Selection<PaneRow> */
    public function observedPaneRows(): Selection
    {
        return new Selection(PaneRow::class, $this->rows);
    }

    /** @return Selection<Client> */
    public function clients(): Selection
    {
        $this->requireComplete(Client::class);

        return $this->observedClients();
    }

    /** @return Selection<Client> */
    public function observedClients(): Selection
    {
        return new Selection(Client::class, $this->clients);
    }

    public function windowById(WindowId $id): Window
    {
        $this->requireComplete(Window::class);

        return $this->windows[$id->value] ?? throw new IncompleteSnapshot("Missing window $id.");
    }

    public function sessionById(SessionId $id): Session
    {
        $this->requireComplete(Session::class);

        return $this->sessions[$id->value] ?? throw new IncompleteSnapshot("Missing session $id.");
    }
}
