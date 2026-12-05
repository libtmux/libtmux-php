<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use Closure;
use LibTmux\Exception\OutputLimitExceeded;
use LibTmux\Exception\OutputLost;
use LibTmux\Exception\TargetGone;
use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Exception\UnverifiableTarget;
use LibTmux\Model\SessionId;
use LibTmux\OutputChunk;
use LibTmux\OutputSubscription;
use LibTmux\Support\Capabilities;
use Revolt\EventLoop\Driver;
use Throwable;
use WeakReference;

/** @internal An attach-only client shared by subscribers to one session on a pinned socket. */
final class ControlConnection
{
    private const int BYTE_LIMIT = 8_388_608;
    private readonly SocketLease $lease;
    private readonly Driver $driver;
    private readonly ControlParser $parser;
    /** @var array<int, array{WeakReference<OutputSubscription>, int}> Subscription and its first record boundary. */
    private array $subscribers = [];
    private int $bytes = 0;
    private ?ChildProcess $child = null;
    private bool $starting = false;
    private bool $ready = false;
    public private(set) bool $closed = false;
    private bool $finishing = false;
    private bool $finished = false;
    private ?string $deferred = null;
    private ?OutputLost $loss = null;
    private ?Throwable $cleanupFailure = null;

    /** @param Closure(self): void $forget */
    public function __construct(
        private readonly Endpoint $endpoint,
        private readonly CommandRunner $runner,
        private readonly ProcessScope $scope,
        private readonly DaemonIdentity $daemon,
        private readonly SessionId $session,
        private readonly Closure $forget,
    ) {
        $this->driver = $scope->driver ?? throw new UnsupportedFeature('Live output requires RevoltRunner.');
        $this->lease = $daemon->lease ?? throw new UnverifiableTarget('Live output requires a verified session socket.');
        $this->parser = new ControlParser($session);
    }

    /** @param (callable(): bool)|null $cancelled */
    public function subscribe(OutputSubscription $subscriber, Deadline $deadline, ?callable $cancelled): void
    {
        $this->requireOpen();
        if ($subscriber->membershipBytes > self::BYTE_LIMIT - $this->bytes) {
            if ($this->subscribers === []) {
                $this->stop();
            }
            throw new OutputLimitExceeded('The session pane membership exceeds the control connection budget.');
        }
        $this->bytes += $subscriber->membershipBytes;
        $id = spl_object_id($subscriber);
        $this->subscribers[$id] = [WeakReference::create($subscriber), PHP_INT_MAX];
        $subscriber->attach($this);
        if (!$this->starting) {
            $this->starting = true;
            try {
                $this->start($deadline, $cancelled);
                $this->ready = true;
            } catch (Throwable $failure) {
                $this->stop($failure instanceof OutputLost ? $failure : new OutputLost('unavailable'));
                throw $failure;
            }
        } else {
            while (!$this->ready) {
                $this->requireOpen();
                $this->scope->check($deadline, $cancelled);
                $this->scope->delay(min(0.002, $deadline->remainingSeconds()));
            }
            $this->verifyClient($deadline, $cancelled);
        }
        $this->requireOpen();
        $this->lease->assertFresh();
        $this->subscribers[$id][1] = $this->parser->boundary();
    }

    /** @param (callable(): bool)|null $cancelled */
    private function start(Deadline $deadline, ?callable $cancelled): void
    {
        $version = $this->runner->run([$this->endpoint->executable, '-V'], $deadline, $this->endpoint->environment, cancelled: $cancelled, output: new OutputPolicy(4096, 4096));
        if ($version->dispatch !== DispatchState::Replied || $version->terminationSignal !== null || $version->exitCode !== 0
            || preg_match('/\Atmux ([^\s]+)\n\z/', $version->stdout, $match) !== 1) {
            throw new UnsupportedFeature('Cannot identify the tmux control client release.');
        }
        Capabilities::requireOutputPair($match[1], $this->daemon->release);
        $this->witness($this->daemon->guard() . '/#{session_id}', '1/' . $this->session->value, $deadline, $cancelled);
        $this->requireOpen();
        $this->lease->assertFresh();
        $this->child = $child = $this->scope->open(
            $this->endpoint->argvAt($this->lease->alias, '-C', 'attach-session', '-E', '-f', 'ignore-size', '-t', $this->session->value),
            $deadline,
            $this->endpoint->environment,
            $cancelled,
            onStdout: $this->receive(...),
            onEnd: fn() => $this->stop(new OutputLost('disconnected')),
        );
        if ($this->closed) {
            $child->close();
            $this->requireOpen();
        }
        while (!$this->parser->attached()) {
            $this->requireOpen();
            $this->scope->check($deadline, $cancelled, DispatchState::Started);
            $this->scope->delay(min(0.002, $deadline->remainingSeconds()));
        }
        $pid = $child->pid;
        $row = $this->ordinary([
            'list-clients', '-f', "#{==:#{client_pid},$pid}", '-F', '#{client_pid}/#{client_name}/#{session_id}/#{client_control_mode}/#{client_flags}',
        ], $deadline, $cancelled);
        $fields = explode('/', rtrim($row->stdout, "\n"));
        $flags = explode(',', $fields[4] ?? '');
        if ($row->dispatch !== DispatchState::Replied || $row->exitCode !== 0 || $row->terminationSignal !== null
            || substr_count($row->stdout, "\n") !== 1 || count($fields) !== 5
            || array_slice($fields, 0, 4) !== [(string) $pid, "client-$pid", $this->session->value, '1']
            || !in_array('ignore-size', $flags, true) || in_array('no-output', $flags, true)) {
            throw new OutputLost('unverified-client');
        }
        $this->verifyClient($deadline, $cancelled);
    }

    /** @param (callable(): bool)|null $cancelled */
    private function verifyClient(Deadline $deadline, ?callable $cancelled): void
    {
        $this->requireOpen();
        $child = $this->child;
        if ($child === null || !$child->isRunning()) {
            throw new OutputLost('disconnected');
        }
        $pid = $child->pid;
        $flags = static fn(string $token): string => '#{m/r:(^|#{a:44})' . $token . '(#{a:44}|$),#{client_flags}}';
        // client_session belongs to the iterated client. session_id alone inherits the outer target.
        $bits = "#{==:#{client_name},client-$pid}" . '#{==:#{client_session},#{session_name}}#{client_control_mode}'
            . $flags('ignore-size') . $flags('no-output');
        $format = $this->daemon->guard() . '/#{session_id}/' . "#{L:#{?#{==:#{client_pid},$pid},$bits,}}";
        try {
            $this->witness($format, '1/' . $this->session->value . '/11110', $deadline, $cancelled);
        } catch (OutputLost $failure) {
            $this->stop($failure);
            throw $failure;
        }
    }

    /** @param (callable(): bool)|null $cancelled */
    private function witness(string $format, string $expected, Deadline $deadline, ?callable $cancelled): void
    {
        $nonce = 'libtmux-output-' . bin2hex(random_bytes(16)) . '-';
        $reply = $this->ordinary(['run-shell', '-t', $this->session->value, '-C', $nonce . $format], $deadline, $cancelled);
        if ($reply->dispatch === DispatchState::Replied && $reply->exitCode === 1 && $reply->terminationSignal === null && $reply->stdout === '') {
            if ($reply->stderr === "unknown command: $nonce$expected\n") {
                return;
            }
            if (str_starts_with($reply->stderr, "can't find session:")) {
                throw new TargetGone('The observed control session is gone.');
            }
        }
        throw new OutputLost('unverified-client');
    }

    /**
     * @param non-empty-list<string> $arguments
     * @param (callable(): bool)|null $cancelled
     */
    private function ordinary(array $arguments, Deadline $deadline, ?callable $cancelled): CommandResult
    {
        $this->requireOpen();
        $this->lease->assertFresh();

        return $this->runner->run($this->endpoint->argvAt($this->lease->alias, ...$arguments), $deadline, $this->endpoint->environment, cancelled: $cancelled, output: new OutputPolicy(65_536, 4096));
    }

    private function requireOpen(): void
    {
        if ($this->closed) {
            throw $this->loss ?? new OutputLost('disconnected');
        }
    }

    private function receive(string $bytes): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $before = $this->parser->bufferedBytes();
            $this->reserve(strlen($bytes));
            try {
                $this->parser->push($bytes, $this->publish(...));
            } finally {
                $this->release($before + strlen($bytes) - $this->parser->bufferedBytes());
            }
        } catch (OutputLimitExceeded) {
            $this->stop(new OutputLost('overflow'));
        } catch (OutputLost $failure) {
            $this->stop($failure);
        }
    }

    private function publish(OutputChunk $chunk, int $record): void
    {
        $payload = null;
        foreach ($this->subscribers as [$reference, $boundary]) {
            $subscriber = $reference->get();
            if ($record > $boundary && $subscriber?->accepts($chunk)) {
                $payload ??= new PendingOutput($this, $chunk);
                $subscriber->enqueue($payload);
            }
        }
    }

    public function reserve(int $bytes): void
    {
        if ($bytes > self::BYTE_LIMIT - $this->bytes) {
            throw new OutputLimitExceeded('The control connection exceeded its 8 MiB pending byte budget.', DispatchState::Started);
        }
        $this->scope->reserveBytes($bytes, DispatchState::Started);
        $this->bytes += $bytes;
    }

    public function release(int $bytes): void
    {
        $this->scope->releaseBytes($bytes);
        $this->bytes -= $bytes;
    }

    public function remove(OutputSubscription $subscriber): void
    {
        $id = spl_object_id($subscriber);
        if (isset($this->subscribers[$id])) {
            unset($this->subscribers[$id]);
            $this->bytes -= $subscriber->membershipBytes;
        }
        if (count($this->subscribers) === 0) {
            $this->stop();
        }
    }

    private function stop(?OutputLost $loss = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->loss = $loss;
        foreach ($this->subscribers as [$reference]) {
            $reference->get()?->end($loss);
        }
        $this->deferred = $this->driver->defer(function (): void {
            $this->deferred = null;
            try {
                $this->finishIfClosed();
            } catch (Throwable) {
                // The owning handle reports its cleanup result on explicit close.
            }
        });
    }

    public function close(): void
    {
        $this->stop();
        $this->finishIfClosed();
    }

    public function finishIfClosed(): void
    {
        if (!$this->closed) {
            return;
        }
        if (!$this->finishing) {
            $this->finishing = true;
            if ($this->deferred !== null) {
                $this->driver->cancel($this->deferred);
                $this->deferred = null;
            }
            try {
                $this->child?->close();
            } catch (Throwable $failure) {
                $this->cleanupFailure = $failure;
            } finally {
                $this->release($this->parser->bufferedBytes());
                $this->parser->discard();
                ($this->forget)($this);
                $this->finished = true;
            }
        }
        while (!$this->finished) {
            $this->scope->delay(0.001);
        }
        if ($this->cleanupFailure !== null) {
            throw $this->cleanupFailure;
        }
    }
}
