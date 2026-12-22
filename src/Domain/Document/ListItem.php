<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class ListItem implements Block
{
    /**
     * @param string $list   Items of one Word list share this value, also with text between them.
     * @param int    $depth  0 for the top level.
     * @param int    $number Position counted by Word, so a list continued after a paragraph keeps its numbers.
     */
    public function __construct(
        public readonly string $list,
        public readonly int $depth,
        public readonly ListStyle $style,
        public readonly int $number,
        public readonly string $html,
    ) {}
}
