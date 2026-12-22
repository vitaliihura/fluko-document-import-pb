<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

use Fluko\DocImport\Domain\Content\PageContent;
use Fluko\DocImport\Domain\Document\Marker;

defined('ABSPATH') || exit;

/**
 * Recognises the pages of a document in the next version of its file: by the
 * text, then by the title, then by similar text. A wrong match would put one
 * text in place of another, so a doubtful section becomes a new page.
 */
final class Matcher
{
    /** Shorter texts, like "To be written", repeat in many sections. */
    private const SHORTEST_TEXT = 40;
    private const SIMILAR = 0.5;

    /** @var array<int, PageContent> Sections without a page, by position. */
    private array $sections = [];

    /** @var array<int, PageRecord> Pages without a section, by id. */
    private array $pages = [];

    /** @var array<int, int> Page by position. */
    private array $matches = [];

    /** @var array<int, list<int>> Positions under a position. */
    private array $under = [];

    /** @var array<int, int> Parent of every page before the update. */
    private array $oldParents = [];

    /** @var array<string, int> */
    private array $sectionTitles;

    /** @var array<string, int> */
    private array $pageTitles;

    /**
     * @param list<PageContent> $sections
     * @param list<PageRecord>   $pages
     */
    private function __construct(array $sections, array $pages, int $rootId)
    {
        foreach ($sections as $section) {
            $this->sections[$section->position] = $section;

            if ($section->parent !== null) {
                $this->under[$section->parent][] = $section->position;
            }
        }

        foreach ($pages as $page) {
            $this->pages[$page->pageId] = $page;
            $this->oldParents[$page->pageId] = $page->parentId;
        }

        $this->sectionTitles = array_count_values(array_map(static fn(PageContent $section): string => self::key($section->source), $sections));
        $this->pageTitles = array_count_values(array_map(static fn(PageRecord $page): string => self::key($page->title), $pages));

        if (isset($this->sections[0], $this->pages[$rootId])) {
            $this->accept(0, $rootId);
        }

        // A page found by one sign helps to find those under and above it. Weak
        // signs wait until the strong ones have nothing more to say.
        $this->repeat(fn() => $this->byText(true), $this->byTitle(...), $this->byPagesUnder(...));
        $this->repeat(fn() => $this->byText(false), $this->bySimilarText(...), $this->byTitle(...), $this->byPagesUnder(...));
    }

    /**
     * @param list<PageContent> $sections
     * @param list<PageRecord>   $pages
     * @param int               $rootId   Page of the document itself.
     *
     * @return array<int, int> Page by position of the section, without new sections.
     */
    public static function match(array $sections, array $pages, int $rootId): array
    {
        $matches = (new self($sections, $pages, $rootId))->matches;
        ksort($matches);

        return $matches;
    }

    private function accept(int $position, int $page): void
    {
        $this->matches[$position] = $page;
        unset($this->sections[$position], $this->pages[$page]);
    }

    private function repeat(callable ...$steps): void
    {
        do {
            $before = count($this->matches);
            array_map(static fn(callable $step) => $step(), $steps);
        } while (count($this->matches) > $before);
    }

    /**
     * @param bool $isStrict A text found several times counts only inside the same chapter.
     */
    private function byText(bool $isStrict): void
    {
        $index = [];

        foreach ($this->pages as $page) {
            if (mb_strlen($page->text) >= self::SHORTEST_TEXT) {
                $index[$page->text][] = $page;
            }
        }

        $sections = array_count_values(array_map(static fn(PageContent $section): string => $section->text, $this->sections));

        foreach ($this->sections as $section) {
            $pages = $index[$section->text] ?? [];
            $isUnique = count($pages) === 1 && $sections[$section->text] === 1;

            $this->acceptBest($section, array_filter(
                $pages,
                fn(PageRecord $page): bool => ! $isStrict || $isUnique || $this->hasSameParent($section, $page),
            ));
        }
    }

    private function byTitle(): void
    {
        $index = [];

        foreach ($this->pages as $page) {
            $index[self::key($page->title)][] = $page;
        }

        foreach ($this->sections as $section) {
            $title = self::key($section->source);
            $isUnique = $this->sectionTitles[$title] === 1 && ($this->pageTitles[$title] ?? 0) === 1;

            // "Overview" of another chapter is another page.
            $this->acceptBest($section, array_filter(
                $index[$title] ?? [],
                fn(PageRecord $page): bool => $isUnique || $this->hasSameParent($section, $page),
            ));
        }
    }

    private function bySimilarText(): void
    {
        $pairs = Similarity::pairs(
            array_map(static fn(PageContent $section): string => $section->text, $this->sections),
            array_map(static fn(PageRecord $page): string => $page->text, $this->pages),
            self::SIMILAR,
        );

        foreach ($pairs as [$position, $page]) {
            if (isset($this->sections[$position], $this->pages[$page])) {
                $this->accept($position, $page);
            }
        }
    }

    /** A renamed chapter without its own text is known by most of its pages. */
    private function byPagesUnder(): void
    {
        $parents = [];
        $all = [];

        foreach ($this->under as $position => $children) {
            foreach ($children as $child) {
                $parent = isset($this->matches[$child]) ? $this->oldParents[$this->matches[$child]] ?? 0 : 0;
                $all[$position] = ($all[$position] ?? 0) + 1;
                $parents[$position][$parent] = ($parents[$position][$parent] ?? 0) + 1;
            }
        }

        foreach ($parents as $position => $counts) {
            foreach ($counts as $page => $count) {
                if (isset($this->sections[$position], $this->pages[$page]) && 2 * $count > $all[$position]) {
                    $this->accept($position, $page);
                }
            }
        }
    }

    /**
     * @param array<PageRecord> $candidates
     */
    private function acceptBest(PageContent $section, array $candidates): void
    {
        $best = null;
        $bestRank = null;

        foreach ($candidates as $page) {
            if (! isset($this->pages[$page->pageId])) {
                continue;
            }

            $rank = [$this->hasSameParent($section, $page) ? 0 : 1, self::key($page->title) === self::key($section->source) ? 0 : 1, abs($page->position - $section->position)];

            if ($bestRank === null || $rank < $bestRank) {
                [$best, $bestRank] = [$page, $rank];
            }
        }

        if ($best !== null) {
            $this->accept($section->position, $best->pageId);
        }
    }

    private function hasSameParent(PageContent $section, PageRecord $page): bool
    {
        return $section->parent !== null && ($this->matches[$section->parent] ?? 0) === $page->parentId;
    }

    private static function key(string $title): string
    {
        return mb_strtolower(Marker::clean($title));
    }
}
