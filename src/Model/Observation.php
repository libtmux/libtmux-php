<?php

declare(strict_types=1);

namespace LibTmux\Model;

use LibTmux\Support\TmuxVersion;
use InvalidArgumentException;
use LibTmux\Exception\UnloadedField;
use LibTmux\Exception\UnsupportedField;
use LibTmux\Format\Catalogue;
use LibTmux\Snapshot;
use UnexpectedValueException;

/** The base of every object in a snapshot. Read a tmux format by name with {@link self::value()}. */
abstract readonly class Observation
{
    /**
     * @internal
     * @param array<string, string|int|bool|null> $values
     */
    public function __construct(protected Snapshot $snapshot, private array $values) {}

    /**
     * Read a native format from this observation by its tmux token.
     *
     * @param string $field The tmux format name, such as `pane_width`.
     * @throws UnsupportedField The captured daemon predates the field.
     * @throws UnloadedField Take a new snapshot that includes the omitted field.
     */
    public function value(string $field): string|int|bool|null
    {
        $definition = Catalogue::fields(static::class)[$field] ?? throw new InvalidArgumentException("Unknown field $field.");
        if (isset($definition[2]) && !TmuxVersion::atLeast($this->snapshot->release, $definition[2])) {
            throw new UnsupportedField("$field requires tmux $definition[2].");
        }
        if (!array_key_exists($field, $this->values)) {
            throw new UnloadedField("$field was omitted from the snapshot projection.");
        }

        return $this->values[$field];
    }

    protected function text(string $token): string
    {
        $value = $this->value($token);

        return is_string($value) ? $value : throw new UnexpectedValueException("Expected a string for $token.");
    }

    protected function integer(string $token): int
    {
        $value = $this->value($token);

        return is_int($value) ? $value : throw new UnexpectedValueException("Expected an integer for $token.");
    }

    protected function boolean(string $token): bool
    {
        $value = $this->value($token);

        return is_bool($value) ? $value : throw new UnexpectedValueException("Expected a boolean for $token.");
    }
}
