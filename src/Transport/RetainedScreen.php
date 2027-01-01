<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\ProgramResult;

/**
 * @internal Retain the newest rendered bytes of a pane while the ordinary client drains one reply.
 * The reply holds a status row, the pane's oldest row if the history can hold a mark, and the numbered rows of one capture.
 * tmux runs the commands of one list without reading the pane in between, so all of it is one moment. A hook of another client
 * can make it wait there. The rows still come from one capture then, and a status that does not fit their number is refused.
 */
final class RetainedScreen
{
    public const int BYTE_LIMIT = 1_048_576;
    public const int HISTORY_ROWS = 200;
    private string $pending = '';
    private ?string $status = null;
    private ?string $oldest = null;
    private ?int $firstRow = null;
    private ?int $nextRow = null;
    private int $received = 0;
    private int $aboveScreen = 0;
    private string $tail = '';
    private bool $bytesClipped = false;
    private bool $startsAtLine = true;

    /** @param ?string $mark The styled cell that the launcher may have put at the start of the history. */
    public function __construct(private readonly ?string $mark) {}

    public function receive(string $chunk): void
    {
        $lines = explode("\n", $this->pending . $chunk);
        $this->pending = array_pop($lines);
        $text = '';
        foreach ($lines as $line) {
            if ($this->status === null) {
                $this->status = $line;
            } elseif ($this->mark !== null && $this->oldest === null) {
                $this->oldest = $line;
            } else {
                $text .= $this->row($line, strlen($text));
            }
        }
        $this->retain($text);
    }

    private function row(string $line, int $before): string
    {
        // Another client's hook can print between two commands. A row carries the number that follows the row above it.
        if (preg_match('/\A(-?[0-9]+) (-|[A-Z]+) /', $line, $prefix) !== 1 || ($this->nextRow !== null && $prefix[1] !== (string) $this->nextRow)) {
            return '';
        }
        $number = (int) $prefix[1];
        $this->firstRow ??= $number;
        $this->nextRow = $number + 1;
        if ($number === 0) {
            $this->aboveScreen = $this->received + $before;
        }
        return substr($line, strlen($prefix[0])) . (str_contains($prefix[2], 'W') ? '' : "\n");
    }

    private function retain(string $text): void
    {
        $this->received += strlen($text);
        $all = $this->tail . $text;
        $excess = strlen($all) - self::BYTE_LIMIT;
        if ($excess > 0) {
            $this->bytesClipped = true;
            $this->startsAtLine = $all[$excess - 1] === "\n";
            $all = substr($all, $excess);
        }
        $this->tail = $all;
    }

    public function status(): string
    {
        return $this->status ?? '';
    }

    /** Whether the reply holds every row that its status row announces. */
    public function holds(PaneStatus $status): bool
    {
        return $this->firstRow === -min($status->historySize, self::HISTORY_ROWS) && $this->nextRow === $status->height;
    }

    /** Whether the history still begins where the program began. */
    public function marked(PaneStatus $status): bool
    {
        return $this->mark !== null && $status->historySize > 0 && $this->oldest === $this->mark;
    }

    /**
     * @param bool $fromStart Whether the reply reaches back to the first row of the program.
     * @param bool $lowered Whether tmux may have deleted rows further down.
     */
    public function result(PaneStatus $status, ?int $signal, bool $fromStart, bool $lowered): ProgramResult
    {
        if ($this->marked($status) && $status->historySize <= self::HISTORY_ROWS && !$this->bytesClipped) {
            // The mark is a row with one blank cell, which the program did not write.
            $this->tail = substr($this->tail, 2);
        }
        if ($this->bytesClipped && !$this->startsAtLine) {
            $end = strpos($this->tail, "\n");
            $this->tail = $end === false ? '' : substr($this->tail, $end + 1);
            $this->startsAtLine = true;
        }
        $cut = max(0, strlen($this->tail) - ($this->received - $this->aboveScreen));
        $visible = substr($this->tail, $cut);
        $preceding = substr($this->tail, 0, $cut);
        $history = self::rows($preceding);
        $firstComplete = $this->bytesClipped ? $this->startsAtLine : $fromStart;
        $lastComplete = str_ends_with($this->tail, "\n");
        $wraps = $preceding !== '' && !str_ends_with($preceding, "\n");
        return new ProgramResult($status->exit, $signal, $visible, $history, !$fromStart || $lowered || $this->bytesClipped, $firstComplete, $lastComplete, $wraps);
    }

    /** @return list<string> */
    private static function rows(string $bytes): array
    {
        if ($bytes === '') {
            return [];
        }
        $rows = explode("\n", $bytes);
        if (str_ends_with($bytes, "\n")) {
            array_pop($rows);
        }
        return $rows;
    }
}
