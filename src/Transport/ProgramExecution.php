<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use LengthException;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\CommandFailed;
use LibTmux\Exception\PaneDied;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\ProgramClosed;
use LibTmux\Exception\ProgramStartFailed;
use LibTmux\Exception\ProgramStatusUnavailable;
use LibTmux\Exception\StaleReference;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\TransportFailure;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Format\Scalar;
use LibTmux\Model\PaneId;
use LibTmux\Model\PaneRef;
use LibTmux\Model\SessionId;
use LibTmux\Model\WindowId;
use LibTmux\PaneTarget;
use LibTmux\ProgramJob;
use LibTmux\ProgramResult;
use Throwable;
use UnexpectedValueException;

/** @internal One private session, one launch token, and one pinned terminal per execution. */
final class ProgramExecution
{
    private const string TARGET = '#{session_id}|#{window_id}|#{pane_id}';
    private const string LIVE = '#{pane_pid}|#{pane_dead}|#{pane_tty}';
    private const string STATUS = '#{pane_dead}|#{pane_dead_status}|#{pane_dead_signal}|#{history_size}|#{history_limit}|#{history_collected}|#{history_generation}|#{pane_width}|#{pane_height}|#{alternate_on}|#{cursor_x}|#{cursor_y}|#{pane_pid}';
    // Seconds between two status polls of a wait: the first pause, and the longest.
    private const float FIRST_POLL = 0.01;
    private const float SLOWEST_POLL = 0.1;
    // An open pane with a recorded status: the reads until two equal ones are no longer needed, and the seconds until any
    // screen will do. tmux answers a read only when it is not stopped, so the reads show that it had time for the output.
    private const int SETTLE_READS = 5;
    private const float SETTLE_SECONDS = 1.0;
    // Seconds a program has to end after the hang-up, after SIGTERM, and after SIGKILL.
    private const float HANGUP_GRACE = 0.5;
    private const float TERM_GRACE = 1.0;
    private const float KILL_GRACE = 1.0;
    private const string INITIAL_SCREEN = '#{history_generation}|#{pane_width}|#{pane_height}|#{history_limit}|#{history_size}|#{cursor_x}|#{cursor_y}|#{alternate_on}|#{scroll-on-clear}';
    private readonly ProgramGate $gate;
    private ?string $historyMark = null;
    private ?int $initialGeneration = null;
    private int $initialWidth = 0;
    private ?PaneId $pane = null;
    private ?SessionId $session = null;
    private ?WindowId $window = null;
    private ?TerminalPin $pin = null;
    private ?string $pid = null;
    private ?string $started = null;
    private int $device = 0;
    private ?ProgramJob $job = null;
    private ?ProgramResult $result = null;
    private DispatchState $staging = DispatchState::NotStarted;
    private DispatchState $program = DispatchState::NotStarted;
    private bool $stagingPermitted = false;
    private bool $collecting = false;
    private int $openReads = 0;
    private ?Deadline $settling = null;
    private bool $recovering = false;
    private bool $recovered = false;
    private bool $removing = false;
    private bool $closed = false;
    private bool $killing = false;
    private bool $cleanupStarted = false;
    private bool $cleanupFinished = false;
    private ?Throwable $closeFailure = null;
    private ?StaleReference $stale = null;
    private int $inFlight = 0;

    /**
     * @param Closure(non-empty-list<string>, DaemonIdentity, Deadline, (callable(): bool)|null, ?string, ?string, OutputPolicy): CommandResult $execute
     * @param Closure(PaneRef): PaneTarget $bind
     * @param Closure(): bool $serverClosed
     * @param Closure(): void $forget
     */
    public function __construct(
        private readonly string $token,
        string $directory,
        private readonly DaemonIdentity $identity,
        private readonly CommandRunner $runner,
        private readonly ProcessScope $processes,
        private readonly Closure $execute,
        private readonly Closure $bind,
        private readonly Closure $serverClosed,
        private readonly Closure $forget,
    ) {
        $this->gate = new ProgramGate($directory . '/job-' . $token);
    }

    /** @param (callable(): bool)|null $cancelled */
    public function start(Program $program, Deadline $deadline, ?callable $cancelled): ProgramJob
    {
        try {
            $this->gate->prepare($this->runner, $deadline, $cancelled);
            $args = $this->gate->launch($program);
            CommandEncoding::branch($args);
            $this->check($deadline, $cancelled);
            $this->staging = DispatchState::Started;
            try {
                $option = '@libtmux_job_' . $this->token;
                $this->stagingPermitted = true;
                $this->command(['set-option', '-s', $option, '1'], $deadline, $cancelled);
                $reply = $this->command(['new-session', '-d', '-P', '-F', self::TARGET, '-e', 'LIBTMUX_PROGRAM=' . $this->token,
                    '-s', 'libtmux-job-' . $this->token, '--', ...$this->gate->placeholder()], $deadline, $cancelled, guard: '#{==:#{' . $option . '},1}');
            } catch (TransportFailure $failure) {
                $this->staging = $failure->dispatch;
                throw $failure;
            }
            $this->identify($reply->stdout);
            $this->staging = DispatchState::Replied;
            $this->revokeStaging($deadline, $cancelled);
            $this->pinClaim(false, $deadline, $cancelled);
            $this->guarded(['set-option', '-p', '-t', (string) $this->pane, 'remain-on-exit', 'on'], $deadline, $cancelled, topology: true, livePid: true);
            // With the default format tmux scrolls a dead pane and draws its own line, which the program did not write.
            $this->guarded(['set-option', '-p', '-t', (string) $this->pane, 'remain-on-exit-format', ''], $deadline, $cancelled, topology: true, livePid: true);
            try {
                $this->guarded(['respawn-pane', '-k', '-t', (string) $this->pane, '--', ...$args], $deadline, $cancelled, topology: true, livePid: true);
            } catch (LengthException $tooLong) {
                // The command with its guards was too long to send, so only the placeholder runs. Remove its session.
                $this->killOwnedSession($deadline, true, $cancelled);
                $this->close();
                // Nothing of this start is left, as before staging.
                $this->staging = DispatchState::NotStarted;
                throw $tooLong;
            }
            $this->pin->close();
            $this->pin = null;
            $this->pinClaim(true, $deadline, $cancelled);
            $this->observeInitialHistory($deadline, $cancelled);
            $this->guarded(['display-message', '-p', '-t', (string) $this->pane, '#{pane_id}'], $deadline, $cancelled, topology: true, livePid: true);
            $this->check($deadline, $cancelled);
            $this->pin?->check();
            $this->gate->release();
            $this->program = DispatchState::Started;
            $this->guarded(['display-message', '-p', '-t', (string) $this->pane, '#{pane_id}'], $deadline, $cancelled);
            $this->program = DispatchState::Replied;
            return $this->handle();
        } catch (Throwable $failure) {
            if ($this->staging === DispatchState::NotStarted) {
                try {
                    $this->revokeStaging(Deadline::afterSeconds(2), null);
                    $this->close();
                } catch (Throwable $cleanup) {
                    throw $this->uncertain($cleanup);
                }
                throw $failure;
            }
            throw $this->uncertain($failure);
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function observeInitialHistory(Deadline $deadline, ?callable $cancelled): void
    {
        $pane = (string) $this->pane;
        $observe = ['display-message', '-p', '-t', $pane, self::INITIAL_SCREEN];
        $state = $this->guarded($observe, $deadline, $cancelled)->stdout;
        $fields = explode('|', rtrim($state, "\n"));
        if (count($fields) !== 9) {
            return;
        }
        [$generation, $width, $height, $limit, $history, $cursorX, $cursorY, $alternate, $scrollOnClear] = $fields;
        try {
            if ($generation !== '') {
                $initialWidth = Scalar::integer($width);
                $this->initialGeneration = Scalar::integer($generation);
                $this->initialWidth = $initialWidth;
                return;
            }
            $height = Scalar::integer($height);
            $limit = Scalar::integer($limit);
        } catch (UnexpectedValueException) {
            return;
        }
        // The native collector drops a tenth of a full history. Leave the entire public row allowance after collection.
        if ($limit - max(1, intdiv($limit, 10)) < RetainedScreen::HISTORY_ROWS || $height > 65536
            || $history !== '0' || $cursorX !== '0' || $cursorY !== '0' || $alternate !== '0' || $scrollOnClear !== '1') {
            return;
        }
        try {
            foreach ([['-g'], ['-gw'], ['-t', $pane], ['-w', '-t', $pane], ['-p', '-t', $pane]] as $scope) {
                $hooks = $this->guarded(['show-hooks', ...$scope], $deadline, $cancelled, output: new OutputPolicy(65536, 4096))->stdout;
                // An unset hook is a bare name. A configured hook carries an array index and a command.
                if (str_contains($hooks, ' ')) {
                    return;
                }
            }
            $visible = $this->guarded(['capture-pane', '-p', '-e', '-J', '-t', $pane], $deadline, $cancelled, output: new OutputPolicy(65536, 4096))->stdout;
        } catch (OutputLimitExceeded) {
            return;
        }
        if ($visible !== str_repeat("\n", $height) || $this->guarded($observe, $deadline, $cancelled)->stdout !== $state) {
            return;
        }
        $colors = array_map(ord(...), str_split(random_bytes(6)));
        $this->historyMark = sprintf("\x1b[38;2;%d;%d;%dm\x1b[58;2;%d;%d;%dm ", ...$colors);
        // ED2 stores the blank cell in history without leaving a scrollable row above the cursor on a later resize.
        $this->gate->markHistory($this->historyMark . "\x1b[39;59m\r\x1b[2J");
        while (!$this->gate->historyMarked()) {
            $this->check($deadline, $cancelled);
            $this->processes->delay(min(0.005, $deadline->remainingSeconds()));
        }
    }

    private function uncertain(Throwable $cause): ProgramStartFailed
    {
        return new ProgramStartFailed($this->token, $this->staging, $this->program, $this->recover(...), $cause);
    }

    private function identify(string $reply): void
    {
        if (preg_match('/\A(\$[0-9]+)\|(@[0-9]+)\|(%[0-9]+)\n\z/', $reply, $values) !== 1) {
            throw new TransportFailure('Cannot identify exactly one staged tmux pane.', DispatchState::Started);
        }
        [$sid, $wid, $pid] = array_slice($values, 1);
        if ($this->pane !== null && ((string) $this->session !== $sid || (string) $this->window !== $wid || (string) $this->pane !== $pid)) {
            throw new StaleReference('The private job pane or one of its parents changed.');
        }
        $this->session = new SessionId($sid);
        $this->window = new WindowId($wid);
        $this->pane = new PaneId($pid);
    }

    /** @param (callable(): bool)|null $cancelled */
    private function pinClaim(bool $program, Deadline $deadline, ?callable $cancelled): void
    {
        do {
            $this->check($deadline, $cancelled);
            $pid = $this->gate->claimedPid($program);
            if ($pid !== null) {
                break;
            }
            $this->processes->delay(min(0.005, $deadline->remainingSeconds()));
        } while (true);
        $target = (string) $this->pane;
        $query = ['display-message', '-p', '-t', $target, self::LIVE];
        $row = $this->command($query, $deadline, $cancelled, $target, $this->guard(true))->stdout;
        if (preg_match('~\A([1-9][0-9]*)\|0\|(/dev/pts/[0-9]+)\n\z~', $row, $v) !== 1 || $v[1] !== $pid) {
            throw new UnverifiableTarget('The launch claim belongs to a different execution.');
        }
        $pin = TerminalPin::open($this->processes, $v[2], $pid, $deadline, $cancelled);
        try {
            if ($this->command($query, $deadline, $cancelled, $target, $this->guard(true))->stdout !== $row) {
                throw new StaleReference('The staged program changed during PTY handoff.');
            }
            $pin->check();
            // The pinned terminal cannot be another one with a reused number, so this process is the pane's.
            $process = self::process($pid);
            if ($process === null || $process['session'] !== $pid || $process['tty'] !== $pin->device) {
                throw new UnverifiableTarget('The launched process does not lead a session on the pinned terminal.');
            }
            $this->pin = $pin;
            $this->pid = $pid;
            $this->started = $process['started'];
            $this->device = $pin->device;
        } catch (Throwable $failure) {
            $pin->close();
            throw $failure;
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function recover(Deadline $deadline, ?callable $cancelled): ?ProgramJob
    {
        try {
            while ($this->recovering) {
                $this->processes->delay(min(0.005, $deadline->remainingSeconds()));
                $this->processes->check($deadline, $cancelled);
            }
            if ($this->recovered) {
                return $this->job;
            }
            if ($this->program === DispatchState::NotStarted && ($this->serverClosed)()) {
                return null;
            }
            $this->recovering = true;
            try {
                $job = $this->reconcile($deadline, $cancelled);
                $this->recovered = true;
                return $job;
            } finally {
                $this->recovering = false;
            }
        } catch (Throwable $failure) {
            throw $this->uncertain($failure);
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function reconcile(Deadline $deadline, ?callable $cancelled): ?ProgramJob
    {
        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }
        $this->check($deadline, $cancelled);
        $this->revokeStaging($deadline, $cancelled);
        do {
            $this->check($deadline, $cancelled);
            $sessions = $this->command(['list-sessions', '-F', '#{session_id}|#{LIBTMUX_PROGRAM}|.'], $deadline, $cancelled)->stdout;
            // From tmux 3.7 a row ends at the field that took over 100 ms. Only a row with its last mark is whole.
        } while (preg_match('/\A(?:\$[0-9]+\|.*\|\.\n)*\z/', $sessions) !== 1);
        $owned = preg_match_all('/^(\$[0-9]+)\|' . $this->token . '\|\.$/m', $sessions, $found);
        if ($owned === 0 && $this->program === DispatchState::NotStarted) {
            $this->close();
            return null;
        }
        if ($owned !== 1) {
            throw new UnverifiableTarget('Cannot reconcile the job to one registered session.');
        }
        $rows = $this->command(['list-panes', '-s', '-t', $found[1][0], '-F', self::TARGET], $deadline, $cancelled)->stdout;
        $this->identify($rows);
        if ($this->program !== DispatchState::NotStarted) {
            $this->guarded(['display-message', '-p', '-t', (string) $this->pane, '#{pane_id}'], $deadline, $cancelled);
            return $this->handle();
        }
        // The program was never released, so the placeholder or the launcher is all that ran here. The launcher can also have
        // given up, or not have claimed its process yet. Both commands name this job's directory, and another client's do not.
        $staged = '#{&&:' . $this->guard(true, pinned: false) . ',#{m:*/job-' . $this->token . '*,#{pane_start_command}}}';
        $this->refuseEmptied($deadline, $cancelled, staged: $staged);
        $this->command(['kill-session', '-t', (string) $this->session], $deadline, $cancelled, (string) $this->pane, $staged);
        $this->close();
        return null;
    }

    /** @param (callable(): bool)|null $cancelled */
    private function revokeStaging(Deadline $deadline, ?callable $cancelled): void
    {
        if ($this->stagingPermitted) {
            $this->command(['set-option', '-suq', '@libtmux_job_' . $this->token], $deadline, $cancelled);
            $this->stagingPermitted = false;
        }
    }

    private function handle(): ProgramJob
    {
        if ($this->job !== null) {
            return $this->job;
        }
        $id = $this->pane ?? throw new TransportFailure('The program has no attributable pane.');
        $pane = new PaneTarget($this->identity->paneRef($id), function (array $args, Deadline $end, ?callable $cancelled, bool $creates = false): ActionReply {
            $this->check($end, $cancelled);
            $input = $args[0] === 'send-keys';
            try {
                $reply = $this->guarded($args, $end, $cancelled, livePid: $input);
            } catch (StaleReference $failure) {
                // tmux can hold the pane of a collected program open. Its recorded status shows that the program is gone.
                $ended = ['display-message', '-p', '-t', (string) $this->pane, '#{pane_dead}|#{pane_dead_status}|#{pane_dead_signal}'];
                if ($input && $this->guarded($ended, $end, $cancelled)->stdout !== "0||\n") {
                    $this->refuseEmptied($end, $cancelled);
                    throw new PaneDied('The program exited before it could receive input.', previous: $failure);
                }
                throw $failure;
            }
            return new ActionReply($reply, $this->identity);
        }, $this->bind, $this->processes);
        return $this->job = new ProgramJob($pane, $this);
    }

    private function guard(bool $topology = false, bool $livePid = false, bool $pinned = true): string
    {
        $fields = ['session_id' => (string) $this->session, 'window_id' => (string) $this->window, 'LIBTMUX_PROGRAM' => $this->token];
        if ($pinned && $this->pin !== null) {
            $fields['pane_tty'] = $this->pin->tty;
        }
        if ($livePid) {
            $fields['pane_pid'] = $this->pid;
            $fields += ['pane_dead' => '0', 'pane_dead_status' => '', 'pane_dead_signal' => ''];
        }
        if ($topology) {
            $fields += ['session_windows' => '1', 'window_panes' => '1', 'window_linked' => '0'];
        }
        $guard = '1';
        foreach ($fields as $field => $expected) {
            $guard = '#{&&:' . $guard . ',#{==:#{' . $field . '},' . $expected . '}}';
        }
        return $guard;
    }

    /**
     * @param non-empty-list<string> $arguments
     * @param (callable(): bool)|null $cancelled
     */
    private function command(array $arguments, Deadline $deadline, ?callable $cancelled, ?string $pane = null, ?string $guard = null, OutputPolicy $output = new OutputPolicy()): CommandResult
    {
        try {
            return ($this->execute)($arguments, $this->identity, $deadline, $cancelled, $pane, $guard, $output);
        } catch (StaleReference|TargetGone) {
            // The guard refused, so nothing ran. From tmux 3.7 a guard also reads as false when its expansion takes over
            // 100 ms, which a busy machine can cause. A job that did change is refused again.
            return ($this->execute)($arguments, $this->identity, $deadline, $cancelled, $pane, $guard, $output);
        }
    }

    /**
     * @param non-empty-list<string> $arguments
     * @param (callable(): bool)|null $cancelled
     */
    private function guarded(array $arguments, Deadline $deadline, ?callable $cancelled, bool $topology = false, bool $livePid = false, OutputPolicy $output = new OutputPolicy(), bool $cleanup = false): CommandResult
    {
        $pin = $this->pin ?? throw new UnverifiableTarget('The program has no verified terminal.');
        $pin->check();
        ++$this->inFlight;
        try {
            $stop = fn(): bool => ($cancelled !== null && $cancelled()) || $this->closed || (!$cleanup && $this->removing) || !$pin->alive();
            $result = $this->command($arguments, $deadline, $stop, (string) $this->pane, $this->guard($topology, $livePid), $output);
            $pin->check(DispatchState::Started);
            return $result;
        } catch (Cancelled $failure) {
            if ($failure->dispatch === DispatchState::NotStarted && ($this->closed || (!$cleanup && $this->removing))) {
                throw new ProgramClosed('The job closed before dispatch.', previous: $failure);
            }
            $pin->check($failure->dispatch);
            throw $failure;
        } finally {
            --$this->inFlight;
            if ($this->closed) {
                $this->releaseIfIdle();
            }
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function check(Deadline $deadline, ?callable $cancelled): void
    {
        if ($this->closed || $this->removing) {
            throw new ProgramClosed('The program job closed before this operation completed.');
        }
        $this->processes->check($deadline, $cancelled);
    }

    /** @param (callable(): bool)|null $cancelled */
    public function wait(Deadline $deadline, ?callable $cancelled): ProgramResult
    {
        $settled = null;
        $doubted = false;
        $pause = self::FIRST_POLL;
        while ($this->result === null) {
            $this->check($deadline, $cancelled);
            if (!$this->collecting) {
                $this->collecting = true;
                try {
                    $target = (string) $this->pane;
                    $query = ['display-message', '-p', '-t', $target, self::STATUS];
                    $row = $this->guarded($query, $deadline, $cancelled)->stdout;
                    if (str_starts_with($row, '1|')) {
                        try {
                            $this->result = $this->capture($query, $row, $deadline, $cancelled);
                        } catch (ProgramStatusUnavailable $failure) {
                            // tmux cuts a status row short as it does a guard. Read the pane once more before giving up.
                            if ($doubted) {
                                throw $failure;
                            }
                            $doubted = true;
                        }
                    } elseif (preg_match('/\A0\|(?:[^|]+\||\|[^|]+\|)/', $row) === 1) {
                        // A pane whose program left unread output stays open while the terminal pin holds its terminal.
                        // tmux has collected the program, so its status is final. Read the screen once it stops changing. A
                        // process that the program left behind can write for ever, so it cannot hold the status back.
                        $this->settling ??= Deadline::afterSeconds(self::SETTLE_SECONDS);
                        $moving = ++$this->openReads >= self::SETTLE_READS;
                        if ($row === $settled || $moving) {
                            $visible = $row !== $settled && $this->settling->remainingSeconds() <= 0.0;
                            $this->result = $this->capture($query, $row, $deadline, $cancelled, open: true, visible: $visible);
                        }
                        $settled = $this->result === null ? $row : null;
                    } elseif (str_ends_with($row, "|\n")) {
                        // The terminal pin keeps the program's terminal open, and tmux then knows its process ID.
                        $this->refuseEmptied($deadline, $cancelled);
                    }
                } catch (TransportFailure $failure) {
                    if ($this->closed || $this->removing) {
                        throw new ProgramClosed('The job closed before its result was collected.', previous: $failure);
                    }
                    throw $failure;
                } finally {
                    $this->collecting = false;
                }
            }
            if ($this->result === null) {
                $this->processes->delay(min($pause, $deadline->remainingSeconds()));
                // A short program is seen within milliseconds. A long one costs ten tmux clients a second.
                $pause = min($pause * 1.5, self::SLOWEST_POLL);
            }
        }
        return $this->result;
    }

    /**
     * @param non-empty-list<string> $query
     * @param (callable(): bool)|null $cancelled
     * @param bool $visible Take the visible screen alone, in one capture. Two captures of a moving screen do not fit together.
     */
    private function capture(array $query, string $row, Deadline $deadline, ?callable $cancelled, bool $open = false, bool $visible = false): ?ProgramResult
    {
        $fields = explode('|', rtrim($row, "\n"));
        if (count($fields) !== 13 || ($fields[1] === '') === ($fields[2] === '')) {
            throw new ProgramStatusUnavailable('tmux did not report one terminal status for the dead pane.');
        }
        [, $exitStatus, $signalName, $historySize, $historyLimit, $collected, $generation, $width, , $alternate] = $fields;
        try {
            $historySize = Scalar::integer($historySize);
            $historyLimit = Scalar::integer($historyLimit);
            $width = Scalar::integer($width);
            $exit = $exitStatus === '' ? null : Scalar::integer($exitStatus);
        } catch (UnexpectedValueException $failure) {
            throw new ProgramStatusUnavailable('tmux reported an invalid terminal status or history dimension.', previous: $failure);
        }
        if ($exit !== null && $exit > 255) {
            throw new ProgramStatusUnavailable('tmux reported an invalid exit status.');
        }
        $signal = $signalName === '' ? null : $this->signalNumber($signalName, $deadline, $cancelled);
        $screen = new RetainedScreen();
        $visibleBytes = 0;
        $target = (string) $this->pane;
        $rows = $historySize;
        $marked = false;
        if ($this->initialGeneration !== null) {
            // Restoring the main screen reflows it once if its width changed. An extra reset may have erased history.
            $expected = $this->initialGeneration + (int) ($width !== $this->initialWidth);
            $knownStart = $generation === (string) $expected && $collected === '0' && $alternate === '0';
        } elseif ($visible) {
            $knownStart = false;
        } else {
            $marked = $this->hasHistoryMark($rows, $deadline, $cancelled);
            if ($marked) {
                --$rows;
            }
            // tmux puts the main screen aside while a program uses the alternate one, so its rows are missing here.
            $knownStart = $marked && $alternate === '0';
        }
        $clipped = $visible || !$knownStart || $historyLimit === 0 || $rows > RetainedScreen::HISTORY_ROWS;
        $this->processes->reserveBytes(RetainedScreen::BYTE_LIMIT);
        try {
            if ($visible) {
                $visibleBytes = PHP_INT_MAX;
                $this->guarded(['capture-pane', '-p', '-J', '-t', $target], $deadline, $cancelled, output: new OutputPolicy(PHP_INT_MAX, 4096, 0, $screen->receive(...)));
                $now = explode('|', $this->guarded($query, $deadline, $cancelled)->stdout);
                if (array_slice($now, 1, 2) !== [$exitStatus, $signalName]) {
                    return null;
                }
            } else {
                $this->guarded(
                    ['capture-pane', '-p', '-J', '-t', $target],
                    $deadline,
                    $cancelled,
                    output: new OutputPolicy(PHP_INT_MAX, 4096, 0, static function (string $chunk) use (&$visibleBytes): void {
                        $visibleBytes += strlen($chunk);
                    }),
                );
                $this->guarded(
                    ['capture-pane', '-p', '-J', '-S', (string) -min($rows, RetainedScreen::HISTORY_ROWS), '-t', $target],
                    $deadline,
                    $cancelled,
                    output: new OutputPolicy(PHP_INT_MAX, 4096, 0, $screen->receive(...)),
                );
                if ($this->guarded($query, $deadline, $cancelled)->stdout !== $row
                    || ($this->initialGeneration === null && $marked !== $this->hasHistoryMark($historySize, $deadline, $cancelled))) {
                    if ($open) {
                        // Output still arrived. The caller reads the pane again.
                        return null;
                    }
                    throw new ProgramStatusUnavailable('The terminal changed during result capture.');
                }
            }
            $this->refuseEmptied($deadline, $cancelled);
            $this->check($deadline, $cancelled);
            return $screen->result($exit, $signal, $visibleBytes, $clipped);
        } finally {
            $this->processes->releaseBytes(RetainedScreen::BYTE_LIMIT);
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function hasHistoryMark(int $rows, Deadline $deadline, ?callable $cancelled): bool
    {
        if ($this->historyMark === null || $rows < 1 || $rows > RetainedScreen::HISTORY_ROWS + 1) {
            return false;
        }
        $oldest = (string) -$rows;
        try {
            $line = $this->guarded(
                ['capture-pane', '-p', '-e', '-J', '-S', $oldest, '-E', $oldest, '-t', (string) $this->pane],
                $deadline,
                $cancelled,
                output: new OutputPolicy(256, 4096),
            )->stdout;
        } catch (OutputLimitExceeded) {
            return false;
        }
        return $line === $this->historyMark . "\n";
    }

    /** @param (callable(): bool)|null $cancelled */
    private function signalNumber(string $name, Deadline $deadline, ?callable $cancelled): int
    {
        $value = $name;
        if (preg_match('/\A(?:SIG)?[A-Z][A-Z0-9+-]*\z/', $name) === 1) {
            $result = $this->runner->run(['/bin/kill', '-l', $name], $deadline, cancelled: $cancelled, output: new OutputPolicy(128, 128));
            $value = $result->exitCode === 0 ? trim($result->stdout) : '';
        }
        if (preg_match('/\A[1-9][0-9]?\z/', $value) === 1 && (int) $value <= 64) {
            return (int) $value;
        }
        throw new ProgramStatusUnavailable('Unknown termination signal ' . $name . '.');
    }

    /**
     * Refuse a pane that another client emptied with `respawn-pane -E`, from tmux 3.8. On 3.8 itself it keeps the program's
     * terminal name and can keep its status, and no format says that it is empty. Later releases clear the name, so the
     * guard refuses first. tmux takes input only for an empty pane, and a pane stays empty until a respawn gives it another
     * terminal, so a check after a capture covers the capture too.
     *
     * @param (callable(): bool)|null $cancelled
     * @param ?string $staged The guard of a job whose program was never released. Null uses the pinned terminal.
     */
    private function refuseEmptied(Deadline $deadline, ?callable $cancelled, bool $cleanup = false, ?string $staged = null): void
    {
        $question = ['display-message', '-I', '-t', (string) $this->pane];
        try {
            $staged === null
                ? $this->guarded($question, $deadline, $cancelled, cleanup: $cleanup)
                : $this->command($question, $deadline, $cancelled, (string) $this->pane, $staged);
        } catch (CommandFailed $failure) {
            if ($failure->diagnostics()['stderr'] === "pane is not empty\n") {
                return;
            }
            throw $failure;
        }
        throw new StaleReference('Another client emptied the pane of this program.');
    }

    /** @param (callable(): bool)|null $cancelled */
    private function killOwnedSession(Deadline $deadline, bool $livePid = false, ?callable $cancelled = null): void
    {
        if (!$livePid) {
            $this->refuseEmptied($deadline, $cancelled, cleanup: true);
        }
        $this->guarded(['kill-session', '-t', (string) $this->session], $deadline, $cancelled, topology: true, livePid: $livePid, cleanup: true);
    }

    /** @return array{session: string, tty: int, started: string}|null A live process's session, controlling terminal and start time. */
    private static function process(string $pid): ?array
    {
        $stat = @file_get_contents("/proc/$pid/stat");
        $fields = is_string($stat) ? explode(' ', substr($stat, (int) strrpos($stat, ') ') + 2)) : [];
        // A zombie or dead task has ended. Only its parent can still collect it.
        if (count($fields) < 20 || in_array($fields[0], ['Z', 'X'], true)) {
            return null;
        }
        return ['session' => $fields[3], 'tty' => (int) $fields[4], 'started' => $fields[19]];
    }

    /**
     * Whether the process checked at launch still runs. A hang-up detaches the terminal from its session leader.
     * @phpstan-impure
     */
    private function running(): bool
    {
        $process = $this->pid === null ? null : self::process($this->pid);
        return $process !== null && $process['started'] === $this->started && $process['session'] === $this->pid
            && in_array($process['tty'], [0, $this->device], true);
    }

    /**
     * End the launched process if it outlived the hang-up of its terminal: SIGTERM after half a second, SIGKILL one
     * second later. Call it once tmux has closed the pane. Processes the program started are left alone.
     */
    public function terminate(): void
    {
        foreach ([[null, self::HANGUP_GRACE], ['TERM', self::TERM_GRACE], ['KILL', self::KILL_GRACE]] as [$signal, $grace]) {
            if (!$this->running()) {
                return;
            }
            if ($signal !== null) {
                // A closed server handle refuses its command runner, so the signal has a child of its own.
                $null = ['file', '/dev/null', 'r+'];
                $kill = proc_open(['/bin/kill', '-' . $signal, (string) $this->pid], [$null, $null, $null], $pipes);
                if ($kill === false || proc_close($kill) === -1) {
                    throw new TransportFailure("Could not send SIG$signal to process " . $this->pid . '.', DispatchState::NotStarted);
                }
            }
            $end = Deadline::afterSeconds($grace);
            while ($this->running() && $end->remainingSeconds() > 0) {
                $this->processes->delay(0.005);
            }
        }
        if ($this->running()) {
            throw new TransportFailure('Process ' . $this->pid . ' outlived SIGKILL.', DispatchState::Replied);
        }
    }

    public function remove(): void
    {
        $this->processes->assertOutsideCallback();
        $this->removing = true;
        $end = Deadline::afterSeconds(2);
        while (!$this->closed && ($this->inFlight !== 0 || $this->killing)) {
            // A timed-out close can be retried. The outstanding operation still owns a live terminal pin.
            $end->check();
            $this->processes->delay(0.005);
        }
        if (!$this->closed) {
            $this->killing = true;
            try {
                try {
                    $this->killOwnedSession($end);
                } catch (TargetGone) {
                    // The pane was this job's only one, so its session holds nothing of the job.
                } catch (CommandFailed $failure) {
                    // No daemon listens on the socket any more. The job's session went with the daemon.
                    if (!str_starts_with($failure->diagnostics()['stderr'], 'no server running on ')) {
                        throw $failure;
                    }
                }
                $this->terminate();
            } catch (StaleReference $failure) {
                // The session or the socket is no longer what this job created. That result is final.
                $this->stale = $failure;
            } finally {
                // Any other failure releases nothing, so the caller can close again.
                $this->killing = false;
            }
        }
        try {
            $this->close();
        } finally {
            if ($this->stale !== null) {
                throw $this->stale;
            }
        }
    }

    /** The server owns final daemon shutdown. Give up only this operation's private resources. */
    public function close(): void
    {
        $this->closed = true;
        $this->releaseIfIdle();
        while ($this->cleanupStarted && !$this->cleanupFinished) {
            $this->processes->delay(0.005);
        }
        if ($this->closeFailure !== null) {
            throw $this->closeFailure;
        }
    }

    private function releaseIfIdle(): void
    {
        if ($this->inFlight !== 0 || $this->cleanupStarted) {
            return;
        }
        $this->cleanupStarted = true;
        foreach ([$this->pin, $this->gate] as $resource) {
            try {
                $resource?->close();
            } catch (Throwable $failure) {
                $this->closeFailure ??= $failure;
            }
        }
        $this->cleanupFinished = true;
        // After a stale close the program can still run. The server keeps this job and ends it with the daemon.
        if ($this->stale === null) {
            ($this->forget)();
        }
    }
}
