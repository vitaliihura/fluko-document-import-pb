<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/** What undo is going to do, for the question before it. */
final class UndoSummary
{
    /**
     * @param int       $toTrash      New pages without later changes.
     * @param int       $toRestore    Updated pages without later changes.
     * @param int       $published    Pages among them that visitors can see.
     * @param list<int> $edited       Pages changed after the import, they stay unless the user agrees.
     * @param list<int> $withChildren New pages with other pages under them, they always stay.
     * @param bool      $isForever    The site has no trash.
     */
    public function __construct(
        public readonly int $toTrash,
        public readonly int $toRestore,
        public readonly int $published,
        public readonly array $edited,
        public readonly array $withChildren,
        public readonly bool $isForever,
    ) {}
}
