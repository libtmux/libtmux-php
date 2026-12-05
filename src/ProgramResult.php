<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;

/**
 * The final rendered terminal and status of one released launch attempt.
 * The capture includes up to 200 physical history rows and 1 MiB of the newest terminal rows. An oversized row is omitted.
 * Clearing or evicting history can remove the beginning of a wrapped line. An unverified first line stays out of {@link self::completeLines()}.
 * On tmux without history counters, the launcher can place one styled blank cell in a pristine pane's scrollback.
 * The native history gains one row and can reach its limit one row earlier. The public capture and its budgets exclude that row.
 * A small or disabled history, disabled scroll-on-clear, owner staging hooks, or a missing mark can leave the first line unverified.
 * tmux can restore the main screen when a program exits the alternate screen and can draw a dead-pane banner.
 * Exit codes 126 and 127 can come from the launcher or the program. The status alone cannot identify which ran.
 */
final readonly class ProgramResult
{
    /**
     * @internal
     * @param list<string> $history Logical rows above the viewport. A row can continue into the viewport.
     */
    public function __construct(
        public ?int $exitCode,
        public ?int $terminationSignal,
        public string $visibleScreen,
        public array $history,
        public bool $clipped,
        public bool $firstLineComplete,
        public bool $lastLineComplete,
        private bool $historyWraps,
    ) {
        if (($exitCode === null) === ($terminationSignal === null)) {
            throw new InvalidArgumentException('A completed program needs one exit status or signal.');
        }
    }

    /**
     * Read complete rendered rows with native soft wraps joined across the viewport boundary.
     *
     * @return list<string>
     */
    public function completeLines(): array
    {
        $history = $this->history;
        $visible = $this->visibleScreen === '' ? [] : explode("\n", $this->visibleScreen);
        if (str_ends_with($this->visibleScreen, "\n")) {
            array_pop($visible);
        }
        if ($this->historyWraps && $history !== [] && $visible !== []) {
            $history[array_key_last($history)] .= array_shift($visible);
        }
        $lines = [...$history, ...$visible];
        if (!$this->firstLineComplete) {
            array_shift($lines);
        }
        if (!$this->lastLineComplete) {
            array_pop($lines);
        }
        return $lines;
    }
}
