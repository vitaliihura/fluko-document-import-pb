<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\ListStyle;

defined('ABSPATH') || exit;

/** Where a numbered paragraph stands in its list. */
final class ListPosition
{
    /**
     * @param ?ListStyle $style Null when a browser cannot draw the number: "1.1", "Article 1", Cyrillic letters.
     * @param string     $label The number as Word prints it, empty for a bullet.
     */
    public function __construct(
        public readonly string $list,
        public readonly int $depth,
        public readonly ?ListStyle $style,
        public readonly int $number,
        public readonly string $label,
    ) {}
}
