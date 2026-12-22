<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\BoldHeadings;
use Fluko\DocImport\Domain\Content\Section;
use Fluko\DocImport\Domain\Content\Splitter;
use Fluko\DocImport\Domain\Content\TreeEdits;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Docx\DocumentIssue;
use Fluko\DocImport\Domain\Docx\Package;
use Fluko\DocImport\Domain\SourceFormat;

defined('ABSPATH') || exit;

final class SourceReader
{
    public function __construct(
        private readonly WorkFolder $folder,
        private readonly DocumentStore $store,
    ) {}

    /**
     * @param string   $workFile Name in the work folder.
     * @param string   $title    Name of a document without a title of its own, may be a file name.
     * @param int|null $level    The best level when null.
     *
     * @throws DocumentError
     */
    public function read(string $workFile, string $title, ?int $level = null, bool $withBold = false, TreeEdits $edits = new TreeEdits()): Source
    {
        wp_raise_memory_limit('admin');

        $package = Package::open($this->folder->path($workFile));
        $document = $this->store->load($workFile) ?? DocumentError::raise(DocumentIssue::Unreadable);

        $boldLines = BoldHeadings::count($document);
        // Who turns bold lines into headings wants pages from them.
        $level ??= $withBold ? BoldHeadings::level($document) : Splitter::suggestLevel($document);
        $document = $withBold ? BoldHeadings::promote($document) : $document;

        return new Source($package, $document, $level, $boldLines, self::sections($document, $level, $title, $edits));
    }

    /**
     * @return non-empty-list<Section>
     */
    public static function sections(Document $document, int $level, string $title, TreeEdits $edits = new TreeEdits()): array
    {
        return Splitter::split($document, $level, SourceFormat::title($title), $edits);
    }

    /**
     * Number of pages for every level that makes a difference.
     *
     * @return array<int, int>
     */
    public static function pagesByLevel(Document $document): array
    {
        $pages = [0 => 1];

        foreach (array_unique(array_map(static fn(Heading $heading): int => $heading->level, $document->headings())) as $level) {
            $pages[$level] = count(Splitter::split($document, $level, ''));
        }

        ksort($pages);

        return $pages;
    }
}
