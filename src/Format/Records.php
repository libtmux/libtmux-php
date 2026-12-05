<?php

declare(strict_types=1);

namespace LibTmux\Format;

use LibTmux\Support\TmuxVersion;
use InvalidArgumentException;
use UnexpectedValueException;

/** @internal Framing for quoted #{q:token} fields. */
final class Records
{
    private const int OPEN = 0;
    private const int INSIDE = 1;
    private const int ESCAPE = 2;
    private const int SEPARATOR = 3;

    private int $state = self::OPEN;
    private int $offset = 0;
    private int $rowBytes = 0;
    private string $field = '';
    private readonly bool $quotedPrint;

    /** @var list<string> */
    private array $row = [];

    /** @var list<list<string>> */
    private array $rows = [];

    public function __construct(
        private readonly int $columns,
        private readonly int $fieldLimit = 262144,
        private readonly int $rowLimit = 1048576,
        private readonly int $byteLimit = 8388608,
        private readonly int $rowCountLimit = 32768,
        ?string $release = null,
    ) {
        $this->quotedPrint = $release !== null && TmuxVersion::atLeast($release, '3.4') && !TmuxVersion::atLeast($release, '3.6');
        if (min($columns, $fieldLimit, $rowLimit, $byteLimit, $rowCountLimit) <= 0) {
            throw new InvalidArgumentException('FORMAT column count and limits must be positive.');
        }
    }

    public function feed(string $chunk): void
    {
        for ($i = 0, $size = strlen($chunk); $i < $size; ++$i) {
            $byte = $chunk[$i];
            if (++$this->offset > $this->byteLimit || ++$this->rowBytes > $this->rowLimit) {
                $this->fail('byte limit exceeded');
            }
            switch ($this->state) {
                case self::OPEN:
                    if (count($this->rows) === $this->rowCountLimit) {
                        $this->fail('row count exceeded');
                    }
                    if ($byte !== '"') {
                        $this->fail('expected opening quote');
                    }
                    $this->state = self::INSIDE;
                    break;
                case self::ESCAPE:
                    if ($this->quotedPrint) {
                        $this->append('\\');
                    }
                    $this->append($byte);
                    $this->state = self::INSIDE;
                    break;
                case self::INSIDE:
                    if ($byte === '\\') {
                        $this->state = self::ESCAPE;
                    } elseif ($byte === '"') {
                        $field = $this->quotedPrint ? $this->decodePrintedField() : $this->field;
                        if (strlen($field) > $this->fieldLimit) {
                            $this->fail('field limit exceeded');
                        }
                        $this->row[] = $field;
                        $this->field = '';
                        $this->state = self::SEPARATOR;
                    } else {
                        $this->append($byte);
                    }
                    break;
                case self::SEPARATOR:
                    $last = count($this->row) === $this->columns;
                    if ($byte !== ($last ? "\n" : "\t")) {
                        $this->fail('wrong column count or delimiter');
                    }
                    if ($last) {
                        $this->rows[] = $this->row;
                        $this->row = [];
                        $this->rowBytes = 0;
                    }
                    $this->state = self::OPEN;
                    break;
            }
        }
    }

    /** @return list<list<string>> */
    public function finish(): array
    {
        if ($this->state !== self::OPEN || $this->row !== []) {
            $this->fail('truncated record');
        }

        return $this->rows;
    }

    private function append(string $byte): void
    {
        if (strlen($this->field) >= $this->fieldLimit * ($this->quotedPrint ? 4 : 1)) {
            $this->fail('field limit exceeded');
        }
        $this->field .= $byte;
    }

    private function decodePrintedField(): string
    {
        // tmux 3.4 and 3.5 run ordinary command output through vis(3) after #{q:...}.
        $field = preg_replace('~\\\\(?=\$[A-Za-z_{])~', '', $this->field);
        if ($field === null) {
            $this->fail('invalid printed field');
        }
        $controls = ['a' => "\x07", 'b' => "\x08", 't' => "\t", 'n' => "\n", 'v' => "\v", 'f' => "\f", 'r' => "\r", 'E' => "\x1b"];
        $decoded = preg_replace_callback(
            '~\\\\(?:([0-3][0-7]{2})|(.))~s',
            static fn(array $escape): string => $escape[1] !== '' ? chr(intval($escape[1], 8)) : ($controls[$escape[2]] ?? $escape[2]),
            $field,
        );
        if ($decoded === null) {
            $this->fail('invalid printed escape');
        }

        return $decoded;
    }

    private function fail(string $reason): never
    {
        $column = count($this->row) + ($this->state === self::SEPARATOR ? 0 : 1);
        throw new UnexpectedValueException(sprintf('FORMAT row %d, column %d, byte %d: %s.', count($this->rows) + 1, $column, $this->offset, $reason));
    }
}
