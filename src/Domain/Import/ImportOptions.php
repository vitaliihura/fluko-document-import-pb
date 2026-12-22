<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

use Fluko\DocImport\Domain\Content\TreeEdits;

defined('ABSPATH') || exit;

/** The choices of the preview screen. */
final class ImportOptions
{
    /**
     * @param int              $level       Headings down to this level start a page, 0 keeps the document on one page.
     * @param bool             $withNumbers Automatic numbers of headings stay in the titles.
     * @param bool             $withBold    Short bold lines count as headings.
     * @param string           $postType    A type with pages under pages, an update keeps the old one.
     * @param int              $parent      Page on the site that the document goes under, an update keeps the old one.
     * @param array<int, true> $fromFile    Positions of pages changed in both places that take the text of the file.
     * @param PageStatus       $status      For new pages only, the others keep theirs.
     * @param string           $builder     Page builder the pages are made for, empty for blocks. An update keeps the old one.
     */
    public function __construct(
        public readonly int $level,
        public readonly bool $withNumbers = true,
        public readonly bool $withBold = false,
        public readonly string $postType = 'page',
        public readonly int $parent = 0,
        public readonly TreeEdits $edits = new TreeEdits(),
        public readonly array $fromFile = [],
        public readonly PageStatus $status = PageStatus::Draft,
        public readonly string $builder = '',
    ) {}

    /**
     * What the next version of the file starts from.
     *
     * @param list<string> $skipped Titles of the sections left out.
     *
     * @return array<string, mixed>
     */
    public function settings(array $skipped): array
    {
        return ['level' => $this->level, 'numbers' => $this->withNumbers, 'bold' => $this->withBold, 'status' => $this->status->value, 'builder' => $this->builder, 'skipped' => $skipped];
    }
}
