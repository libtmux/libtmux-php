<?php

declare(strict_types=1);

namespace LibTmux\Format;

use InvalidArgumentException;
use LibTmux\Model\Window;
use UnexpectedValueException;

/** @internal */
final readonly class Projection
{
    /** @var list<string> */
    public array $tokens;

    /** @var array<string, string> */
    private array $kinds;

    /**
     * @param list<string> $models
     * @param list<string> $omit
     */
    public function __construct(array $models, private string $release, array $omit = [], private bool $windowLayoutWitness = false)
    {
        $tokens = Catalogue::projection($models, $release, $omit);
        $kinds = [];
        foreach ($models as $model) {
            foreach (Catalogue::fields($model) as $token => [, $kind]) {
                $kinds[$token] = $kind;
            }
        }
        if ($windowLayoutWitness) {
            $tokens[] = 'window_layout';
            $kinds['window_layout'] = Catalogue::fields(Window::class)['window_layout'][1];
        }
        $this->tokens = $tokens;
        $this->kinds = $kinds;
    }

    public function template(): string
    {
        $format = Catalogue::template($this->tokens);
        // One active pane per window carries the full layout alongside that listing's placements.
        return $this->windowLayoutWitness ? str_replace('#{q:window_layout}', '#{?pane_active,#{q:window_layout},}', $format) : $format;
    }

    /**
     * @return list<array<string, int|string|bool|null>>
     */
    public function decode(string $bytes): array
    {
        $framer = new Records(count($this->tokens), release: $this->release);
        $framer->feed($bytes);
        $rows = [];
        foreach ($framer->finish() as $index => $values) {
            $row = [];
            foreach ($this->tokens as $column => $token) {
                try {
                    $row[$token] = Catalogue::convert($this->kinds[$token], $values[$column]);
                } catch (InvalidArgumentException|UnexpectedValueException $failure) {
                    throw new UnexpectedValueException(sprintf('FORMAT row %d, column %d (%s): %s', $index + 1, $column + 1, $token, $failure->getMessage()), previous: $failure);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
