<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** A cell as the file has it: a cell merged down is known only by the rows below. */
final class RawCell
{
    /**
     * @param ?bool $merge True starts a cell that grows down, false goes on with the one above.
     */
    public function __construct(
        public readonly string $html,
        public readonly int $columns = 1,
        public readonly ?bool $merge = null,
    ) {}
}
