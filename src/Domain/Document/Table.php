<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Table implements Block
{
    /**
     * @param list<TableRow> $rows
     */
    public function __construct(
        public readonly array $rows,
        public readonly string $caption = '',
    ) {}

    public function withCaption(string $caption): self
    {
        return new self($this->rows, $caption);
    }
}
