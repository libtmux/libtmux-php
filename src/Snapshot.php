<?php

declare(strict_types=1);

namespace LibTmux;

use LibTmux\Exception\IncompleteSnapshot;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Client;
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
    ) {
        $sessions = $windows = $links = $panes = $rows = $clients = [];
        $sessionCounts = $windowCounts = $physicalRows = $occurrences = [];
        foreach ($sessionRows as $row) {
            $session = new Session($this, $row);
            $id = $session->id->value;
            if (isset($sessions[$id])) {
                $diagnostics[] = "Duplicate session $id.";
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
                $diagnostics[] = "Duplicate window link $key.";
                continue;
            }
            $links[$key] = $link;
            $sessionCounts[$sid] = ($sessionCounts[$sid] ?? 0) + 1;
            if (!isset($sessions[$sid])) {
                $diagnostics[] = "Window link $key lacks its session.";
            }
            $data = array_intersect_key($row, Catalogue::fields(Window::class));
            if (!isset($windows[$wid])) {
                $windows[$wid] = new Window($this, $data);
                $physicalRows[$wid] = $data;
            } elseif ($physicalRows[$wid] !== $data) {
                $diagnostics[] = "Conflicting observations for window $wid.";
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
                $diagnostics[] = "Conflicting observations for pane $id.";
            }
            $key = $row['session_id'] . ':' . $row['window_index'];
            $pane = $panes[$id];
            $wid = $pane->windowId->value;
            $windowCounts[$wid][$id] = true;
            if (!isset($links[$key]) || $links[$key]->windowId->value !== $wid) {
                $diagnostics[] = "Pane $id lacks its observed window link $key.";
                continue;
            }
            if (isset($occurrences[$key][$id])) {
                $diagnostics[] = "Duplicate pane $id on window link $key.";
            }
            $occurrences[$key][$id] = true;
            $rows[] = new PaneRow($links[$key], $pane);
        }
        foreach ($sessions as $sid => $session) {
            if (($sessionCounts[$sid] ?? 0) !== $session->value('session_windows')) {
                $diagnostics[] = "Incomplete window links for session $sid.";
            }
        }
        foreach ($links as $key => $link) {
            $wid = $link->windowId->value;
            if (count($occurrences[$key] ?? []) !== $windows[$wid]->value('window_panes')
                || count($windowCounts[$wid] ?? []) !== $windows[$wid]->value('window_panes')) {
                $diagnostics[] = "Incomplete pane membership for window link $key.";
            }
        }
        $clientKeys = [];
        foreach ($clientRows as $row) {
            $client = new Client($this, $row);
            $key = serialize([$client->pid, $client->created, $client->name, $client->tty]);
            if (isset($clientKeys[$key])) {
                $diagnostics[] = "Duplicate observation for client PID $client->pid.";
                continue;
            }
            $clientKeys[$key] = true;
            if ($client->sessionId !== null && !isset($sessions[$client->sessionId->value])) {
                $diagnostics[] = "Client PID $client->pid lacks its observed session.";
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
    }

    public function complete(): bool
    {
        return $this->diagnostics === [];
    }

    public function requireComplete(): void
    {
        if (!$this->complete()) {
            throw new IncompleteSnapshot(implode(' ', array_slice($this->diagnostics, 0, 5)));
        }
    }

    /** @return Selection<Session> */
    public function sessions(): Selection
    {
        $this->requireComplete();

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
        $this->requireComplete();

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
        $this->requireComplete();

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
        $this->requireComplete();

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
        $this->requireComplete();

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
        $this->requireComplete();

        return $this->observedClients();
    }

    /** @return Selection<Client> */
    public function observedClients(): Selection
    {
        return new Selection(Client::class, $this->clients);
    }

    public function windowById(WindowId $id): Window
    {
        $this->requireComplete();

        return $this->windows[$id->value] ?? throw new IncompleteSnapshot("Missing window $id.");
    }

    public function sessionById(SessionId $id): Session
    {
        $this->requireComplete();

        return $this->sessions[$id->value] ?? throw new IncompleteSnapshot("Missing session $id.");
    }
}
