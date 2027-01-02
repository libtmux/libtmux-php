<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\ProgramStatusUnavailable;
use LibTmux\Format\Scalar;
use UnexpectedValueException;

/** @internal What one status row says about the pane of a program. */
final readonly class PaneStatus
{
    public const string FORMAT = '#{pane_dead}|#{pane_dead_status}|#{pane_dead_signal}|#{history_size}|#{history_limit}|#{history_collected}|#{history_generation}|#{pane_width}|#{pane_height}|#{alternate_on}|#{cursor_x}|#{cursor_y}|#{pane_pid}|#{pane_pipe}|.';

    /**
     * @param string $signal The signal's name or number as tmux prints it, or an empty string.
     * @param bool $piped Whether another client has `pipe-pane` copy the output to a command.
     */
    private function __construct(
        public bool $dead,
        public ?int $exit,
        public string $signal,
        public int $historySize,
        public int $historyLimit,
        public string $collected,
        public string $generation,
        public int $width,
        public int $height,
        public bool $alternate,
        public string $pid,
        public bool $piped,
    ) {}

    /** Null for a row that tmux cut short. From tmux 3.7 a row ends at the field that took over 100 ms, before its last mark. */
    public static function parse(string $row): ?self
    {
        if (!str_ends_with($row, '|.')) {
            return null;
        }
        $fields = explode('|', $row);
        if (count($fields) !== 15 || ($fields[1] !== '' && $fields[2] !== '')) {
            throw new ProgramStatusUnavailable('tmux did not report one terminal status for the pane.');
        }
        try {
            $status = new self(
                $fields[0] === '1',
                $fields[1] === '' ? null : Scalar::integer($fields[1]),
                $fields[2],
                Scalar::integer($fields[3]),
                Scalar::integer($fields[4]),
                $fields[5],
                $fields[6],
                Scalar::integer($fields[7]),
                Scalar::integer($fields[8]),
                $fields[9] === '1',
                $fields[12],
                $fields[13] === '1',
            );
        } catch (UnexpectedValueException $failure) {
            throw new ProgramStatusUnavailable('tmux reported an invalid terminal status or history dimension.', previous: $failure);
        }
        if ($status->exit !== null && $status->exit > 255) {
            throw new ProgramStatusUnavailable('tmux reported an invalid exit status.');
        }
        return $status;
    }

    /** Whether tmux has recorded how the program ended. It can still hold the pane open. */
    public function ended(): bool
    {
        return $this->exit !== null || $this->signal !== '';
    }
}
