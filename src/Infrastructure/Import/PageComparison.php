<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\PlainLines;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\MarkerKind;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;

defined('ABSPATH') || exit;

/** The site and the file side by side, for a page changed in both places. */
final class PageComparison
{
    public function __construct(
        private readonly ImportRepository $imports,
        private readonly DocumentRepository $documents,
        private readonly SourceReader $reader,
        private readonly UpdatePlanner $planner,
        private readonly PageStore $pages,
        private readonly ImageLibrary $library,
    ) {}

    /**
     * @return string Rows of a table, empty when the texts are the same.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    public function rows(int $importId, int $position, ImportOptions $options): string
    {
        $import = $this->imports->find($importId);
        $document = $import === null ? null : $this->documents->find($import->documentId);

        if ($import === null || $document === null) {
            ImportError::raise(ImportIssue::NotFound);
        }

        $source = $this->reader->read($import->workFile, $this->planner->title($document), $options->level, $options->withBold);
        $page = $this->planner->plan($document, $source, $options)->pages[$position] ?? null;

        if ($page === null || $page->record === null) {
            ImportError::raise(ImportIssue::NotFound);
        }

        // Addresses do not matter here, only the text is compared.
        $values = new ImportValues([], [], $this->pages, $this->library);
        $text = static fn(string $html): string => Marker::replace($html, static fn(MarkerKind $kind, string $value): string => match ($kind) {
            MarkerKind::Gap => '[' . $values->gap($value) . ']',
            MarkerKind::Number => $value,
            default => '',
        });
        $id = $page->record->pageId;
        $site = [...PlainLines::of((string) get_post($id)?->post_content), ...array_merge(...array_map(PlainLines::of(...), $this->pages->notes($id)))];
        $file = [...PlainLines::of($text($page->page->markup)), ...array_merge(...array_map(static fn(array $note): array => PlainLines::of($text($note['content'])), $page->page->notes))];

        // The kit styles the rows, the table of WordPress brings its own look and headings.
        $table = wp_text_diff(implode("\n", $site), implode("\n", $file), ['show_split_view' => true]);

        if (! is_string($table) || preg_match('~<tbody>(.*)</tbody>~s', $table, $body) !== 1) {
            return '';
        }

        return trim((string) preg_replace('~<span[^>]*dashicons[^>]*></span>~', '', $body[1]));
    }
}
