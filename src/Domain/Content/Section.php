<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\Paragraph;

defined('ABSPATH') || exit;

/** A part of the document that becomes one page. */
final class Section
{
    /**
     * @param int          $position  Order in the document, 0 for the page of the document itself.
     * @param int|null     $parent    Position of the page above.
     * @param string       $number    Automatic number of the heading, empty when there is none.
     * @param list<string> $bookmarks Bookmarks inside the heading, links to them lead to the page.
     * @param list<Block>  $blocks
     * @param string       $newTitle  Set by the user in the preview.
     */
    public function __construct(
        public readonly int $position,
        public readonly ?int $parent,
        public readonly string $title,
        public readonly string $number,
        public readonly array $bookmarks,
        public readonly array $blocks,
        public readonly string $newTitle = '',
    ) {}

    public function hasContent(): bool
    {
        foreach ($this->blocks as $block) {
            if (! $block instanceof Paragraph || Marker::isVisible($block->html)) {
                return true;
            }
        }

        return false;
    }
}
