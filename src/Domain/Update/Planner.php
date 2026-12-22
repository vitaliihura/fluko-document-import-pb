<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

use Fluko\DocImport\Domain\Content\PageContent;

defined('ABSPATH') || exit;

/**
 * Compares three versions of every page: the last import, the site and the
 * new file. Titles and texts are compared apart, so a page renamed on the
 * site still gets its new text.
 */
final class Planner
{
    /** @var array<string, true> */
    private readonly array $skipped;

    /**
     * @param callable(int): ?SitePage $site     Null for a page that is not on the site.
     * @param list<string>             $skipped  Titles of the sections left out the last time.
     * @param array<int, string>       $titles   Given by the user in the preview, by position.
     * @param array<int, true>         $fromFile Positions of pages changed in both places that take the text of the file.
     */
    public function __construct(
        private $site,
        array $skipped,
        private readonly array $titles = [],
        private readonly array $fromFile = [],
    ) {
        $this->skipped = array_fill_keys($skipped, true);
    }

    /**
     * @param list<PageContent> $all     The whole file. A section the user left out still owns its page.
     * @param list<PageContent> $chosen  Sections to import.
     * @param list<PageRecord>  $records
     */
    public function plan(array $all, array $chosen, array $records, int $rootId): UpdatePlan
    {
        $matches = Matcher::match($all, $records, $rootId);
        $byId = [];

        foreach ($records as $record) {
            $byId[$record->pageId] = $record;
        }

        $pages = [];

        foreach ($chosen as $page) {
            $record = $byId[$matches[$page->position] ?? 0] ?? null;
            $site = $record === null ? null : ($this->site)($record->pageId);
            $wasSkipped = isset($this->skipped[$page->source]) && ($record === null || $record->isMissing);
            $isLeftOut = $page->position > 0 && ($wasSkipped || ($record !== null && $site === null));

            if ($record === null || $site === null) {
                $pages[$page->position] = new PagePlan($page, Change::Added, null, $isLeftOut);

                continue;
            }

            unset($byId[$record->pageId]);
            $title = isset($this->titles[$page->position]) ? null : self::ownTitle($page, $record, $site->title);
            $pages[$page->position] = new PagePlan(
                $title === null ? $page : $page->titled(...$title),
                $this->change($page, $record, $site, $title !== null),
                $record,
                $isLeftOut,
            );
        }

        return new UpdatePlan($pages, array_values($byId));
    }

    private function change(PageContent $page, PageRecord $record, SitePage $site, bool $isTitleKept): Change
    {
        $isNewInFile = $record->sourceHash !== $page->hash;
        $isRenamed = ! $isTitleKept && $record->title !== $page->source;

        return match (true) {
            $record->savedHash === $site->hash => $isNewInFile || $isRenamed ? Change::Updated : Change::Same,
            ! $isNewInFile => Change::Kept,
            isset($this->fromFile[$page->position]) => Change::Replaced,
            default => Change::Conflict,
        };
    }

    /**
     * A title given by people, in the preview or on the site. It stays, only
     * the number in front of it follows the file.
     *
     * @return array{string, string}|null Prefix and name.
     */
    private static function ownTitle(PageContent $page, PageRecord $record, string $stored): ?array
    {
        $title = str_replace('&lt;', '<', $stored);
        $hasNumber = $record->prefix !== '' && str_starts_with($title, $record->prefix);
        $name = match (true) {
            $stored === $record->shown => $record->name,
            $hasNumber => substr($title, strlen($record->prefix)),
            default => $title,
        };

        if ($name === $page->source || ($stored === $record->shown && $name === $record->title)) {
            return null;
        }

        return [$hasNumber ? $page->prefix : '', $name];
    }
}
