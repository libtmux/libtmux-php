<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\TransportFailure;
use Revolt\EventLoop\Driver;
use WeakMap;

/** @internal One ledger for all handles using the same application driver. */
final class ProcessBudget
{
    /** @var WeakMap<Driver, self>|null */
    private static ?WeakMap $loops = null;
    /** @var array<int, int> */
    private array $active = [];
    /** @var array<int, int> The places of children that stay, by handle. */
    private array $residents = [];
    /** @var array<int, array<int, true>> */
    private array $waiting = [];
    private int $next = 0;
    private int $queued = 0;
    private int $children = 0;
    private int $bytes = 0;
    private int $subscriptions = 0;

    public static function forDriver(?Driver $driver): self
    {
        if ($driver === null) {
            return new self();
        }
        self::$loops ??= new WeakMap();

        return self::$loops[$driver] ??= new self();
    }

    /**
     * Take a place for one child. Short commands wait for theirs. A child that stays gets none beyond the seventh of a handle
     * or the 31st of an event loop, so that one remains for short commands.
     *
     * @param (callable(): bool)|null $cancelled
     */
    public function acquire(ProcessScope $scope, bool $resident, Deadline $deadline, ?callable $cancelled, int $requestBytes): void
    {
        $scope->check($deadline, $cancelled);
        $id = spl_object_id($scope);
        if ($resident) {
            $full = match (true) {
                ($this->residents[$id] ?? 0) >= 7 => 'server handle',
                array_sum($this->residents) >= 31 => 'event loop',
                default => null,
            };
            if ($full !== null) {
                throw new TransportFailure("This $full has no place left for another program or output subscription. Close one first.");
            }
            $this->residents[$id] = ($this->residents[$id] ?? 0) + 1;
        }
        try {
            $this->enter($scope, $deadline, $cancelled, $requestBytes);
        } catch (\Throwable $failure) {
            $this->leave($id, $resident);
            throw $failure;
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function enter(ProcessScope $scope, Deadline $deadline, ?callable $cancelled, int $requestBytes): void
    {
        $id = spl_object_id($scope);
        if ($this->waiting === [] && ($this->active[$id] ?? 0) < 8 && $this->children < 32) {
            $this->admit($id);

            return;
        }
        if (count($this->waiting[$id] ?? []) >= 64 || $this->queued >= 256) {
            throw new TransportFailure('The finite command queue is full.');
        }
        $this->reserveBytes($requestBytes, DispatchState::NotStarted);
        $ticket = ++$this->next;
        $this->waiting[$id][$ticket] = true;
        ++$this->queued;
        $this->dispatch();
        try {
            while ($this->pending($id, $ticket)) {
                $scope->delay(min(0.005, $deadline->remainingSeconds()));
                $scope->check($deadline, $cancelled);
            }
        } catch (\Throwable $failure) {
            if (!$this->pending($id, $ticket)) {
                $this->release($scope, false);
            } else {
                unset($this->waiting[$id][$ticket]);
                --$this->queued;
                if ($this->waiting[$id] === []) {
                    unset($this->waiting[$id]);
                }
            }
            throw $failure;
        } finally {
            $this->releaseBytes($requestBytes);
        }
    }

    private function pending(int $id, int $ticket): bool
    {
        return isset($this->waiting[$id][$ticket]);
    }

    private function leave(int $id, bool $resident): void
    {
        if ($resident && --$this->residents[$id] === 0) {
            unset($this->residents[$id]);
        }
    }

    public function release(ProcessScope $scope, bool $resident): void
    {
        $id = spl_object_id($scope);
        $this->leave($id, $resident);
        if (--$this->active[$id] === 0) {
            unset($this->active[$id]);
        }
        --$this->children;
        $this->dispatch();
    }

    private function admit(int $id): void
    {
        $this->active[$id] = ($this->active[$id] ?? 0) + 1;
        ++$this->children;
    }

    private function dispatch(): void
    {
        while ($this->children < 32) {
            foreach ($this->waiting as $id => $queue) {
                if (($this->active[$id] ?? 0) >= 8) {
                    continue;
                }
                // Move each served handle behind its peers. Its own requests retain FIFO order.
                $next = array_key_first($queue);
                unset($queue[$next], $this->waiting[$id]);
                if ($queue !== []) {
                    $this->waiting[$id] = $queue;
                }
                --$this->queued;
                $this->admit($id);
                continue 2;
            }
            break;
        }
    }

    public function reserveBytes(int $bytes, DispatchState $dispatch): void
    {
        if ($bytes > 33_554_432 - $this->bytes) {
            throw new OutputLimitExceeded('Pending data exceeds the 32 MiB event loop budget.', $dispatch);
        }
        $this->bytes += $bytes;
    }

    public function releaseBytes(int $bytes): void
    {
        $this->bytes -= $bytes;
    }

    public function reserveSubscription(): void
    {
        if ($this->subscriptions >= 64) {
            throw new OutputLimitExceeded('The event loop already has 64 output subscriptions.');
        }
        ++$this->subscriptions;
    }

    public function releaseSubscription(): void
    {
        --$this->subscriptions;
    }
}
