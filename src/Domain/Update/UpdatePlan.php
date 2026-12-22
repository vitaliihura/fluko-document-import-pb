<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

defined('ABSPATH') || exit;

/** Everything an update is going to do, before it does anything. */
final class UpdatePlan
{
    /**
     * @param array<int, PagePlan> $pages  By position.
     * @param list<PageRecord>     $unused Pages the new version has no section for.
     */
    public function __construct(
        public readonly array $pages,
        public readonly array $unused,
    ) {}

    /** Not a single section is known: most likely this is another document. */
    public function isAnotherDocument(): bool
    {
        foreach ($this->pages as $position => $page) {
            if ($position > 0 && $page->record !== null) {
                return false;
            }
        }

        return count($this->unused) > 1;
    }

    /**
     * @return array<string, int> Number of pages by change.
     */
    public function counts(): array
    {
        return array_count_values(array_map(static fn(PagePlan $page): string => $page->change->value, $this->pages));
    }
}
