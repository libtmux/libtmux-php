<?php

declare(strict_types=1);

namespace LibTmux;

use Closure;
use LibTmux\Exception\Cancelled;
use LibTmux\Exception\EndpointUnavailable;
use LibTmux\Exception\OutputLost;
use LibTmux\Exception\TimedOut;
use LibTmux\Model\Session;
use LibTmux\Transport\ControlConnection;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\DispatchState;
use LibTmux\Transport\PendingOutput;
use LibTmux\Transport\ProcessScope;
use LogicException;
use SplQueue;
use Throwable;

/**
 * A bounded feed of output from the physical panes in one observed session.
 *
 * Each subscriber queues up to 256 unread chunks and 1 MiB (1,048,576 bytes) of decoded
 * pane output. A chunk exceeding either allowance ends that subscriber and discards its queue.
 *
 * Subscribers to the same session on one server handle share a control connection. Each wire
 * record may contain up to 1 MiB before its newline. The connection allows 8 MiB of pending
 * data. Each frozen pane ID and each queue entry costs 128 bytes, plus the ID bytes for membership.
 * The connection also counts incoming wire bytes and charges each shared chunk payload once.
 *
 * All handles on one Revolt driver share 64 subscription slots and 32 MiB of pending data
 * with other operations. If a wire record or shared budget overflows during delivery, every
 * subscriber on the affected connection loses its queue. At admission, {@see Server::watchOutput()}
 * throws {@see \LibTmux\Exception\OutputLimitExceeded} if a slot or frozen membership cannot fit.
 */
final class OutputSubscription
{
    // Charge the membership key and queue node separately from the shared payload.
    private const int ENTRY_BYTES = 128;
    /** @var array<string, true> */
    private array $members = [];
    /** @var SplQueue<PendingOutput> */
    private readonly SplQueue $queue;
    private int $queuedBytes = 0;
    /** @internal */
    public private(set) int $membershipBytes = 0;
    private ?ControlConnection $connection = null;
    private bool $closed = false;
    private bool $reading = false;
    private ?OutputLost $loss = null;
    /** @var (Closure(): void)|null */
    private ?Closure $wake = null;

    /** @internal */
    public function __construct(private readonly ProcessScope $scope, Session $session)
    {
        $this->queue = new SplQueue();
        $scope->reserveSubscription();
        try {
            foreach ($session->paneRows() as $row) {
                $id = $row->pane->id->value;
                if (!isset($this->members[$id])) {
                    $cost = self::ENTRY_BYTES + strlen($id);
                    $scope->reserveBytes($cost);
                    $this->membershipBytes += $cost;
                    $this->members[$id] = true;
                }
            }
        } catch (Throwable $error) {
            $scope->releaseBytes($this->membershipBytes);
            $scope->releaseSubscription();
            throw $error;
        }
    }

    private function __clone() {}

    /** @internal */
    public function attach(ControlConnection $connection): void
    {
        $this->connection = $connection;
    }

    /** @internal */
    public function accepts(OutputChunk $chunk): bool
    {
        if (!isset($this->members[$chunk->paneId->value])) {
            return false;
        }
        if ($this->queue->count() >= 256 || strlen($chunk->bytes) > 1_048_576 - $this->queuedBytes) {
            $this->end(new OutputLost('overflow'));

            return false;
        }

        return true;
    }

    /** @internal */
    public function enqueue(PendingOutput $payload): void
    {
        $this->connection?->reserve(self::ENTRY_BYTES);
        $this->queue->enqueue($payload);
        $this->queuedBytes += strlen($payload->chunk->bytes);
        $this->wakeReader();
    }

    /**
     * Wait for the next pane fragment. A clean close wakes its reader and returns null.
     *
     * A terminal loss discards buffered output. See {@see self subscription limits} and
     * {@see OutputLost::$reason loss reasons and recovery}. tmux can also omit output silently,
     * so dashboards should periodically redraw from a fresh pane capture.
     *
     * @param Deadline $deadline When to stop waiting. The subscription stays open.
     * @param (callable(): bool)|null $cancelled Checked while the library waits. Return true to cancel the call.
     * @throws TimedOut The caller’s deadline expired. The subscription remains available.
     * @throws Cancelled The caller cancelled this read.
     * @throws LogicException Another reader is pending on this subscription.
     * @throws OutputLost Capture the pane's current screen and subscribe from a fresh session observation.
     */
    public function next(Deadline $deadline, ?callable $cancelled = null): ?OutputChunk
    {
        $this->scope->assertOutsideCallback();
        if ($this->reading) {
            throw new LogicException('An output subscription already has a pending reader.');
        }
        $this->reading = true;
        try {
            while (true) {
                if (!$this->closed) {
                    $this->checkWait($deadline, $cancelled);
                }
                if ($this->loss !== null) {
                    throw $this->loss;
                }
                if ($this->closed) {
                    return null;
                }
                if (!$this->queue->isEmpty()) {
                    $payload = $this->queue->dequeue();
                    $this->connection?->release(self::ENTRY_BYTES);
                    $this->queuedBytes -= strlen($payload->chunk->bytes);

                    return $payload->chunk;
                }
                $driver = $this->scope->driver ?? throw new LogicException('An output reader requires the Revolt driver.');
                $suspension = $driver->getSuspension();
                $this->wake = static fn() => $suspension->resume();
                $timeout = $deadline->remainingSeconds();
                $timer = $driver->delay($cancelled === null ? $timeout : min(0.01, $timeout), $this->wakeReader(...));
                try {
                    $suspension->suspend();
                } finally {
                    $driver->cancel($timer);
                    $this->wake = null;
                }
            }
        } finally {
            $this->reading = false;
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function checkWait(Deadline $deadline, ?callable $cancelled): void
    {
        try {
            $this->scope->check($deadline, $cancelled, DispatchState::Started);
        } catch (Cancelled|TimedOut|EndpointUnavailable $failure) {
            // A cancellation source may have suspended while a second fiber closed this reader.
            if (!$this->closed) {
                throw $failure;
            }
        }
    }

    private function wakeReader(): void
    {
        $wake = $this->wake;
        $this->wake = null;
        if ($wake !== null) {
            $wake();
        }
    }

    /** @internal End an epoch without suspending inside a pipe callback. */
    public function end(?OutputLost $loss = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->loss = $loss;
        $this->connection?->release(self::ENTRY_BYTES * $this->queue->count());
        while (!$this->queue->isEmpty()) {
            $this->queue->dequeue();
        }
        $this->members = [];
        $this->scope->releaseBytes($this->membershipBytes);
        $this->scope->releaseSubscription();
        $this->connection?->remove($this);
        $this->wakeReader();
    }

    /** Detach the observer after the last subscriber closes. */
    public function close(): void
    {
        $this->scope->assertOutsideCallback();
        $this->end();
        $this->connection?->finishIfClosed();
    }

    /** End the subscription if it is still open. */
    public function __destruct()
    {
        $this->end();
    }
}
