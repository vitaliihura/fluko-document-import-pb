<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

use Fluko\DocImport\Domain\Content\PageContent;

defined('ABSPATH') || exit;

/** What happens to one section of the new version. */
final class PagePlan
{
    /**
     * @param PageContent     $page      With the title the page is going to have.
     * @param PageRecord|null $record    Null for a new page.
     * @param bool            $isLeftOut Deleted on the site or not imported the last time, so it does not come back by itself.
     */
    public function __construct(
        public readonly PageContent $page,
        public readonly Change $change,
        public readonly ?PageRecord $record,
        public readonly bool $isLeftOut,
    ) {}
}
