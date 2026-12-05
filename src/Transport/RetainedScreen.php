<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\ProgramResult;

/** @internal Retain the newest rendered bytes while the ordinary client drains the capture. */
final class RetainedScreen
{
    public const int BYTE_LIMIT = 1_048_576;
    public const int HISTORY_ROWS = 200;
    private string $tail = '';
    private bool $bytesClipped = false;
    private bool $startsAtLine = true;

    public function receive(string $chunk): void
    {
        $all = $this->tail . $chunk;
        $excess = strlen($all) - self::BYTE_LIMIT;
        if ($excess > 0) {
            $this->bytesClipped = true;
            $this->startsAtLine = $all[$excess - 1] === "\n";
            $all = substr($all, $excess);
        }
        $this->tail = $all;
    }

    public function result(?int $exit, ?int $signal, int $visibleBytes, bool $historyClipped): ProgramResult
    {
        if ($this->bytesClipped && !$this->startsAtLine) {
            $end = strpos($this->tail, "\n");
            $this->tail = $end === false ? '' : substr($this->tail, $end + 1);
            $this->startsAtLine = true;
        }
        $cut = max(0, strlen($this->tail) - $visibleBytes);
        $visible = substr($this->tail, $cut);
        $preceding = substr($this->tail, 0, $cut);
        $history = self::rows($preceding);
        $firstComplete = $this->bytesClipped ? $this->startsAtLine : !$historyClipped;
        $lastComplete = str_ends_with($this->tail, "\n");
        $wraps = $preceding !== '' && !str_ends_with($preceding, "\n");
        return new ProgramResult($exit, $signal, $visible, $history, $historyClipped || $this->bytesClipped, $firstComplete, $lastComplete, $wraps);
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
