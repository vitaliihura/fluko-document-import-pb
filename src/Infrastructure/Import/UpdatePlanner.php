<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\ContentWriter;
use Fluko\DocImport\Domain\Content\PageContent;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Domain\Update\Planner;
use Fluko\DocImport\Domain\Update\UpdatePlan;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;

defined('ABSPATH') || exit;

/** Compares a new version of a file with the pages of its document. */
final class UpdatePlanner
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly PageStore $pages,
    ) {}

    /**
     * @param array{id: int, title: string, root_id: int, settings: array<string, mixed>} $document
     * @param list<PageContent>|null                                                       $chosen  Pages to import, all of them when null.
     */
    public function plan(array $document, Source $source, ImportOptions $options, ?array $chosen = null): UpdatePlan
    {
        $sections = SourceReader::sections($source->document, $source->level, $this->title($document));
        $all = ContentWriter::write($source->document, $sections, $source->level, $options->withNumbers, $source->package->fingerprint(...))['pages'];
        $skipped = $document['settings']['skipped'] ?? [];
        $records = $this->documents->records($document['id']);
        _prime_post_caches(array_map(static fn(PageRecord $record): int => $record->pageId, $records), false);
        $planner = new Planner(
            $this->pages->current(...),
            array_values(array_filter(is_array($skipped) ? $skipped : [], is_string(...))),
            $options->edits->titles,
            $options->fromFile,
        );

        return $planner->plan($all, $chosen ?? $all, $records, $document['root_id']);
    }

    /**
     * A file without a title keeps the one of the document: the name of the
     * new file is often "manual-final-2".
     *
     * @param array{id: int, title: string, root_id: int, settings: array<string, mixed>} $document
     */
    public function title(array $document): string
    {
        return $this->documents->page($document['root_id'])->title ?? $document['title'];
    }

    /**
     * Titles of the sections left out, they stay out in the next version.
     *
     * @param array<int, true> $skipped By position.
     *
     * @return list<string>
     */
    public static function skippedTitles(Source $source, array $skipped): array
    {
        $titles = [];

        foreach (SourceReader::sections($source->document, $source->level, '') as $section) {
            if (isset($skipped[$section->position])) {
                $titles[] = $section->title;
            }
        }

        return $titles;
    }
}
