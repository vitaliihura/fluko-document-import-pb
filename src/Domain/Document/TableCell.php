<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class TableCell
{
    public function __construct(
        public readonly string $html,
        public readonly int $columns = 1,
        public readonly int $rows = 1,
    ) {}
}
