<?php

declare(strict_types=1);

namespace LibTmux\Transport;

use InvalidArgumentException;
use LibTmux\Exception\OutputLost;
use LibTmux\Model\PaneId;
use LibTmux\Model\SessionId;
use LibTmux\OutputChunk;

/** @internal Parses the stdout of an attach-only control client. It never issues a control command. */
final class ControlParser
{
    private const int LINE_LIMIT = 1_048_576;
    private string $partial = '';
    private int $records = 0;
    private ?string $guard = null;
    private bool $started = false;
    private bool $attached = false;
    private ?OutputLost $loss = null;

    public function __construct(private readonly SessionId $session) {}

    public function attached(): bool
    {
        return $this->attached;
    }

    /** A subscriber must skip a record that was already in progress when it joined. */
    public function boundary(): int
    {
        return $this->records + (int) ($this->partial !== '');
    }

    public function bufferedBytes(): int
    {
        return strlen($this->partial);
    }

    /** Release retained bytes when this connection closes. */
    public function discard(): void
    {
        $this->loss ??= new OutputLost('disconnected');
        $this->partial = '';
    }

    /** @param callable(OutputChunk, int): void $output */
    public function push(string $bytes, callable $output): void
    {
        if ($this->loss !== null) {
            throw $this->loss;
        }
        try {
            $this->parse($bytes, $output);
        } catch (OutputLost $failure) {
            $this->loss = $failure;
            throw $failure;
        }
    }

    /** @param callable(OutputChunk, int): void $output */
    private function parse(string $bytes, callable $output): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $end = strpos($bytes, "\n", $offset);
            $size = ($end === false ? $length : $end) - $offset;
            if (strlen($this->partial) + $size > self::LINE_LIMIT) {
                throw new OutputLost('overflow');
            }
            $this->partial .= substr($bytes, $offset, $size);
            if ($end === false) {
                return;
            }
            $line = $this->partial;
            $this->partial = '';
            ++$this->records;
            $this->record($line, $output);
            $offset = $end + 1;
        }
    }

    /** @param callable(OutputChunk, int): void $output */
    private function record(string $line, callable $output): void
    {
        [$token, $arguments] = array_pad(explode(' ', $line, 2), 2, '');
        if ($this->guard !== null) {
            // The attach command has an empty reply. Arbitrary block text cannot be attributed to a pane.
            if ($line !== '%end ' . $this->guard) {
                throw new OutputLost('protocol');
            }
            $this->guard = null;
            $this->started = true;
            return;
        }
        switch ($token) {
            case '%pause':
                throw new OutputLost('paused');
            case '%exit':
                throw new OutputLost('disconnected');
            case '%begin':
                if ($this->started || preg_match('/\A[0-9]+ [0-9]+ 0\z/', $arguments) !== 1) {
                    throw new OutputLost('protocol');
                }
                $this->guard = $arguments;
                return;
            case '%session-changed':
                if (!$this->started) {
                    throw new OutputLost('protocol');
                }
                if (!str_starts_with($arguments, $this->session->value . ' ')) {
                    throw new OutputLost('session-changed');
                }
                $this->attached = true;
                return;
            case '%output':
            case '%extended-output':
                $chunk = $this->output($arguments, $token === '%extended-output');
                if ($this->attached) {
                    $output($chunk, $this->records);
                }
                return;
            case '%client-detached':
            case '%client-session-changed':
            case '%continue':
            case '%layout-change':
            case '%pane-mode-changed':
            case '%paste-buffer-changed':
            case '%paste-buffer-deleted':
            case '%session-renamed':
            case '%session-window-changed':
            case '%sessions-changed':
            case '%unlinked-window-add':
            case '%unlinked-window-close':
            case '%unlinked-window-renamed':
            case '%window-add':
            case '%window-close':
            case '%window-pane-changed':
            case '%window-renamed':
                return;
            default:
                // Free-form notifications can contain newlines. Their next line has no reliable pane attribution.
                throw new OutputLost('protocol');
        }
    }

    private function output(string $arguments, bool $extended): OutputChunk
    {
        $space = strpos($arguments, ' ');
        if ($space === false) {
            throw new OutputLost('protocol');
        }
        try {
            $pane = new PaneId(substr($arguments, 0, $space));
        } catch (InvalidArgumentException) {
            throw new OutputLost('protocol');
        }
        $data = substr($arguments, $space + 1);
        if ($extended) {
            $end = strpos($data, ' : ');
            if ($end === false || preg_match('/\A[0-9]+(?: |$)/D', substr($data, 0, $end)) !== 1) {
                throw new OutputLost('protocol');
            }
            $data = substr($data, $end + 3);
        }
        if (preg_match('/[\x00-\x1f]/', $data)) {
            throw new OutputLost('protocol');
        }
        if (str_contains($data, '\\')) {
            $data = preg_replace_callback('/\\\\([0-3][0-7]{2})?/', static function (array $match): string {
                if (!isset($match[1])) {
                    throw new OutputLost('protocol');
                }
                return chr(intval($match[1], 8));
            }, $data) ?? throw new OutputLost('protocol');
        }

        return new OutputChunk($pane, $data);
    }
}
