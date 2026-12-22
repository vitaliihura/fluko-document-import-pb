<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\ContentWriter;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Docx\Package;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\ItemKind;
use Fluko\DocImport\Domain\Link\DocumentLink;
use Fluko\DocImport\Domain\SourceFormat;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Infrastructure\Builder\Builders;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Infrastructure\Storage\ItemRepository;
use Fluko\DocImport\Infrastructure\Storage\Transaction;
use Fluko\DocImport\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/** Reads the file and stores everything to do, so later steps never parse it again. */
final class ImportStarter
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
        private readonly ItemRepository $items,
        private readonly WorkFolder $folder,
        private readonly SourceReader $reader,
        private readonly UpdatePlanner $planner,
        private readonly Builders $builders,
        private readonly Logger $logger,
    ) {}

    /**
     * Keeps a file, FileReading reads it. A file that cannot be read is not kept.
     *
     * @param string $file       Path of the uploaded file, stays where it is.
     * @param string $fileName   Name on the computer of the user.
     * @param int    $documentId Document this is a new version of, 0 for a new one.
     *
     * @return int Number of the import.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    public function upload(string $file, string $fileName, int $userId, int $documentId = 0): int
    {
        return $this->add($this->folder->keep($file), $fileName, $userId, $documentId);
    }

    /**
     * The same for a file that is in the work folder already.
     *
     * @param array<string, mixed> $details What to remember about the source of the file.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    public function add(string $workFile, string $fileName, int $userId, int $documentId = 0, array $details = []): int
    {
        try {
            if ($documentId > 0) {
                $this->document($documentId);
            }

            if (preg_match('/\.(?:md|markdown)$/i', $fileName) === 1) {
                $this->folder->wrap($workFile, 'document.md');
            }

            // A file of another kind is clear at once.
            $package = Package::open($this->folder->path($workFile));
            SourceFormat::of($package) === SourceFormat::Word && $package->mainPart();

            return $this->imports->add($documentId, $userId, $fileName, $workFile, $details);
        } catch (\Throwable $error) {
            $this->folder->delete($workFile);

            throw $error;
        }
    }

    /** Removes a file that has no import. */
    public function drop(string $workFile): void
    {
        $this->folder->delete($workFile);
    }

    /** Removes a file that was uploaded but not imported. */
    public function discard(int $importId): void
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);

        if (! in_array($import->state, [ImportState::Reading, ImportState::Preview], true)) {
            ImportError::raise(ImportIssue::AlreadyStarted);
        }

        $this->folder->delete($import->workFile);
        $this->imports->delete($importId);
    }

    /**
     * @return int Number of the document.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    public function start(int $importId, ImportOptions $options): int
    {
        $import = $this->preview($importId);
        $document = $import->documentId > 0 ? $this->document($import->documentId) : null;
        // An update keeps the builder of the pages.
        $builder = $document === null ? $options->builder : (is_string($document['settings']['builder'] ?? null) ? $document['settings']['builder'] : '');
        $builder === '' || $this->builders->find($builder) !== null || ImportError::raise(ImportIssue::NoBuilder);
        $title = $document === null ? $import->fileName : $this->planner->title($document);
        $source = $this->reader->read($import->workFile, $title, $options->level, $options->withBold, $options->edits);
        $content = ContentWriter::write($source->document, $source->sections, $options->level, $options->withNumbers, $source->package->fingerprint(...));
        $plan = $document === null ? null : $this->planner->plan($document, $source, $options, $content['pages']);
        $settings = ['builder' => $builder] + $options->settings(UpdatePlanner::skippedTitles($source, $options->edits->skipped));
        $details = ['parent' => $options->parent, 'type' => $options->postType, 'status' => $options->status->value, 'builder' => $builder, 'losses' => $source->losses()];

        if ($document !== null && $plan !== null) {
            $details = [
                'parent' => $this->documents->page($document['root_id'])->parentId ?? 0,
                'type' => $this->type($document),
                'changes' => $plan->counts(),
                // Undo needs them.
                'before' => array_diff_key($document, ['id' => 0]),
                'retired' => array_values(array_map(
                    static fn(PageRecord $record): int => $record->pageId,
                    array_filter($plan->unused, static fn(PageRecord $record): bool => ! $record->isMissing),
                )),
            ] + $details;
        }

        // One transaction, because a half of a document must never start.
        $documentId = Transaction::run(function () use ($importId, $import, $content, $details, $settings, $document, $plan): int {
            // The first request takes the preview, a second click finds it gone.
            if (! $this->imports->begin($importId, $details)) {
                ImportError::raise(ImportIssue::AlreadyStarted);
            }

            $title = ($plan->pages[0]->page ?? $content['pages'][0])->title();

            if ($document === null) {
                $documentId = $this->documents->add($title, $settings);
                $this->imports->setDocument($importId, $documentId);
            } else {
                $documentId = $document['id'];
                $this->documents->lock($documentId);

                if (! $this->imports->areFinished($documentId, $importId)) {
                    ImportError::raise(ImportIssue::Unfinished);
                }

                $this->documents->update($documentId, $title, $settings);
                $this->documents->markMissing($details['retired'] ?? [], true);
            }

            $this->keepLink($documentId, $import);

            foreach ($content['pages'] as $page) {
                $planned = $plan->pages[$page->position] ?? null;
                $data = $planned === null ? $page->toArray() : ['change' => $planned->change->value] + $planned->page->toArray();
                $this->items->add($importId, ItemKind::Page, $page->position, $data, $planned->record->pageId ?? 0);
            }

            foreach ($content['images'] as $position => $image) {
                $this->items->add($importId, ItemKind::Image, $position, get_object_vars($image));
            }

            return $documentId;
        });

        $this->logger->info('Import started.', ['import' => $importId, 'pages' => count($content['pages']), 'images' => count($content['images'])]);

        return $documentId;
    }

    /** The next version can be taken from the same place. */
    private function keepLink(int $documentId, ImportRecord $import): void
    {
        $url = $import->details['link'] ?? '';
        $mark = $import->details['mark'] ?? '';

        if (is_string($url) && $url !== '' && is_string($mark)) {
            $link = $this->documents->link($documentId) ?? new DocumentLink($url, $import->userId);
            $this->documents->setLink($documentId, $link->with(['url' => $url, 'applied' => $mark, 'seen' => $mark, 'issue' => '', 'failures' => 0]));
        }
    }

    /**
     * A document that can take a new version.
     *
     * @return array{id: int, title: string, root_id: int, settings: array<string, mixed>}
     *
     * @throws ImportError
     */
    private function document(int $id): array
    {
        $document = $this->documents->find($id) ?? ImportError::raise(ImportIssue::NotFound);

        return $this->imports->areFinished($id) ? $document : ImportError::raise(ImportIssue::Unfinished);
    }

    /**
     * An update keeps the type of the pages.
     *
     * @param array{id: int, title: string, root_id: int, settings: array<string, mixed>} $document
     */
    private function type(array $document): string
    {
        foreach ([$document['root_id'], ...array_map(static fn(PageRecord $record): int => $record->pageId, $this->documents->records($document['id']))] as $id) {
            $type = get_post_type($id);

            if ($type !== false) {
                return $type;
            }
        }

        return 'page';
    }

    /**
     * @throws ImportError
     */
    private function preview(int $importId): ImportRecord
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);

        return $import->state === ImportState::Preview ? $import : ImportError::raise(ImportIssue::AlreadyStarted);
    }
}
