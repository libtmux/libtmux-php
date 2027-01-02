<?php

declare(strict_types=1);

namespace LibTmux;

use InvalidArgumentException;

/**
 * The final rendered terminal and status of one released launch attempt.
 *
 * The capture includes up to 200 physical history rows and 1 MiB of the newest terminal rows. An oversized row is omitted.
 * When the 1 MiB bound trims the front of the capture, the partial first line is dropped so the cut never splits a UTF-8 code
 * point. Text comes from tmux's rendered screen: carriage returns overwrite from column 0 instead of appearing in the string,
 * wide and combining cells stay as UTF-8 bytes, and invalid UTF-8 bytes appear as tmux's replacement character (`U+FFFD`).
 * Clearing or evicting history can remove the beginning of a wrapped line. An unverified first line stays out of {@link self::completeLines()}.
 *
 * On tmux without history counters, the launcher can place one styled blank cell in a pristine pane's scrollback.
 * The native history gains one row and can reach its limit one row earlier. The public capture and its budgets exclude that row.
 * A small or disabled history, disabled scroll-on-clear, owner staging hooks, or a missing mark can leave the first line unverified.
 *
 * tmux deletes rows below the cursor when a window gets lower, and counts nothing. {@link self::$clipped} is therefore true once
 * a read of the program's status has seen the window get lower. A window that gets lower and higher again between two reads,
 * or while nothing waits for the program, can lose rows unnoticed.
 *
 * tmux can restore the main screen when a program exits the alternate screen. A visit to the alternate screen in the middle of
 * a wrapped line makes {@link self::completeLines()} return the parts before and after it as two lines.
 * Exit codes 126 and 127 can come from the launcher or the program. The status alone cannot identify which ran.
 */
final readonly class ProgramResult
{
    /**
     * @internal
     * @param ?int $exitCode The exit code, or null when a signal ended the program.
     * @param ?int $terminationSignal The number of the signal that ended the program, or null when it exited.
     * @param string $visibleScreen The text of the final screen. Wrapped rows are joined and trailing spaces are kept.
     * @param list<string> $history Logical rows above the viewport. A row can continue into the viewport.
     * @param bool $clipped Whether rows that the terminal showed are missing or may be missing.
     * @param bool $firstLineComplete Whether the first captured line is known to start where the program started it. A lower window can still have cut its end.
     * @param bool $lastLineComplete Whether the last captured line ends with a line break.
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
     * The last row is left out while tmux marks it as wrapped, as it does once a text was too long for that row.
     *
     * Once the window got lower, a wrapped line can lack its end, or go on with what the program wrote later. Nothing marks
     * such a line. {@link self::$clipped} is true only if a read of the program's status saw the lower window.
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
