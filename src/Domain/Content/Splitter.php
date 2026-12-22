<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\MarkerKind;
use Fluko\DocImport\Domain\Document\Paragraph;

defined('ABSPATH') || exit;

/** Cuts a document into pages by its headings. */
final class Splitter
{
    /** The first level with more than one heading, 0 for a document of one page. */
    public static function suggestLevel(Document $document): int
    {
        $count = array_count_values(array_map(static fn(Heading $heading): int => $heading->level, $document->headings()));
        ksort($count);

        foreach ($count as $level => $headings) {
            if ($headings > 1) {
                return $level;
            }
        }

        return 0;
    }

    /**
     * @param int    $level    Headings down to this level start a page.
     * @param string $fallback Title of the document when the text has none.
     *
     * @return non-empty-list<Section> Positions stay the same whatever the edits are.
     */
    public static function split(Document $document, int $level, string $fallback, TreeEdits $edits = new TreeEdits()): array
    {
        $name = self::nameHeading($document, $level);
        $drafts = [new SectionDraft(0, null, $document->title !== '' ? $document->title : ($name?->text() ?? $fallback))];
        $skipped = [];
        $current = 0;
        $position = 0;

        foreach ($document->blocks as $block) {
            if (! $block instanceof Heading || ($block !== $name && $block->level > $level)) {
                $drafts[$current]->blocks[] = $block;

                continue;
            }

            if ($block !== $name) {
                $position++;
                $parent = $current;

                while ($drafts[$parent]->level >= $block->level) {
                    $parent = (int) $drafts[$parent]->parent;
                }

                $current = $position;
                $drafts[$current] = new SectionDraft($block->level, $parent, $block->text(), $block->number);

                if (isset($edits->skipped[$position]) || isset($skipped[$parent])) {
                    $skipped[$position] = true;
                }
            }

            array_push($drafts[$current]->bookmarks, ...Marker::values($block->html, MarkerKind::Bookmark));

            // A title of a page cannot hold a note, so the note opens the page.
            foreach (Marker::values($block->html, MarkerKind::Note) as $note) {
                $drafts[$current]->blocks[] = new Paragraph($document->notes[$note] ?? '');
            }
        }

        $sections = [];

        foreach (array_diff_key($drafts, $skipped) as $position => $draft) {
            $sections[] = new Section($position, $draft->parent, $draft->title, $draft->number, $draft->bookmarks, $draft->blocks, trim($edits->titles[$position] ?? ''));
        }

        // The page of the document itself is never skipped.
        return $sections === [] ? throw new \LogicException('A document without pages.') : $sections;
    }

    /**
     * The only top heading above the rest is the name of the whole document,
     * unless a paragraph in the Title style says otherwise.
     */
    private static function nameHeading(Document $document, int $level): ?Heading
    {
        $headings = $document->headings();
        $first = $headings[0] ?? null;

        if ($first === null || ($document->title !== '' && $document->title !== $first->text())) {
            return null;
        }

        foreach (array_slice($headings, 1) as $heading) {
            if ($heading->level <= $first->level) {
                return null;
            }
        }

        // Without a split it is a title only at the very start of the text.
        return $level === 0 ? ($document->blocks[0] === $first ? $first : null) : ($first->level < $level ? $first : null);
    }
}
