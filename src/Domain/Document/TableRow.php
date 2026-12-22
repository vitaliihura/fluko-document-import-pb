<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/**
 * A row keeps its cells in one string: a price list with a hundred thousand
 * cells as objects would not fit into the memory of a small server.
 */
final class TableRow
{
    /** Characters no document can hold: XML forbids them. */
    private const CELL = "\x1E";
    private const VALUE = "\x1F";

    private function __construct(
        public readonly string $packed,
        public readonly bool $isHeader,
    ) {}

    /**
     * @param list<TableCell> $cells
     */
    public static function of(array $cells, bool $isHeader = false): self
    {
        return new self(implode('', array_map(
            static fn(TableCell $cell): string => self::CELL . $cell->html . ($cell->columns > 1 || $cell->rows > 1 ? self::VALUE . $cell->columns . self::VALUE . $cell->rows : ''),
            $cells,
        )), $isHeader);
    }

    public static function unpack(string $packed, bool $isHeader): self
    {
        return new self($packed, $isHeader);
    }

    /**
     * @return list<TableCell>
     */
    public function cells(): array
    {
        return array_map(static function (string $cell): TableCell {
            $values = explode(self::VALUE, $cell);

            return new TableCell($values[0], (int) ($values[1] ?? 1), (int) ($values[2] ?? 1));
        }, array_slice(explode(self::CELL, $this->packed), 1));
    }
}
