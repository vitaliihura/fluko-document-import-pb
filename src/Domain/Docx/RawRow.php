<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;

defined('ABSPATH') || exit;

/**
 * Rows are kept one by one, so a huge table can be read in several requests.
 * The cells share one string for the same reason as in TableRow.
 */
final class RawRow implements Block
{
    private const CELL = "\x1E";
    private const VALUE = "\x1F";

    private function __construct(
        public readonly string $packed,
        public readonly bool $isHeader,
    ) {}

    /**
     * @param list<RawCell> $cells
     */
    public static function of(array $cells, bool $isHeader = false): self
    {
        return new self(implode('', array_map(
            static fn(RawCell $cell): string => self::CELL . $cell->html . self::VALUE . $cell->columns . self::VALUE . ($cell->merge === null ? '' : (int) $cell->merge),
            $cells,
        )), $isHeader);
    }

    public static function unpack(string $packed, bool $isHeader): self
    {
        return new self($packed, $isHeader);
    }

    /**
     * @return list<RawCell>
     */
    public function cells(): array
    {
        return array_map(static function (string $cell): RawCell {
            [$html, $columns, $merge] = explode(self::VALUE, $cell) + ['', '1', ''];

            return new RawCell($html, (int) $columns, $merge === '' ? null : $merge === '1');
        }, array_slice(explode(self::CELL, $this->packed), 1));
    }
}
