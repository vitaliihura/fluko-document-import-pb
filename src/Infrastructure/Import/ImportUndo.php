<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\ItemKind;
use Fluko\DocImport\Domain\Import\ItemState;
use Fluko\DocImport\Domain\Import\Progress;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Extension\PublicHooks;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Infrastructure\Storage\ItemRecord;
use Fluko\DocImport\Infrastructure\Storage\ItemRepository;
use Fluko\DocImport\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * Takes back the last import of a document: new pages go to the trash,
 * updated ones get their old content. Pictures stay in the media library,
 * other pages may use them by now.
 */
final class ImportUndo
{
    private const CHUNK = 50;

    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
        private readonly ItemRepository $items,
        private readonly PageStore $pages,
        private readonly WorkFolder $folder,
        private readonly ImportRunner $runner,
        private readonly ImportLock $lock,
        private readonly Logger $logger,
    ) {}

    /**
     * @throws ImportError
     */
    public function summary(int $importId): UndoSummary
    {
        $this->import($importId);
        $trash = 0;
        $restore = 0;
        $published = 0;
        $edited = [];
        $withChildren = [];
        $own = array_fill_keys($this->items->objects($importId, ItemKind::Page), true);

        for ($position = -1; ($items = $this->items->pages($importId, $position, self::CHUNK)) !== []; $position = $items[count($items) - 1]->position) {
            foreach ($items as $item) {
                if (! $this->pages->exists($item->objectId) || $item->state === ItemState::Undone) {
                    continue;
                }

                if ($item->backup === [] && $this->pages->otherChildren($item->objectId, $own)) {
                    $withChildren[] = $item->objectId;
                } elseif ($this->isEdited($item)) {
                    $edited[] = $item->objectId;
                } else {
                    $item->backup === [] ? $trash++ : $restore++;
                    $published += get_post_status($item->objectId) === 'publish' ? 1 : 0;
                }
            }
        }

        return new UndoSummary($trash, $restore, $published, $edited, $withChildren, ! (bool) EMPTY_TRASH_DAYS);
    }

    /**
     * @param bool $withEdited The user agreed to lose changes made after the import.
     *
     * @throws ImportError
     */
    public function step(int $importId, bool $withEdited, ?Budget $budget = null): Progress
    {
        return $this->lock->hold(
            $importId,
            fn(): Progress => $this->work($this->import($importId), $withEdited, $budget ?? new Budget()),
            fn(): Progress => $this->runner->progress($importId, true),
        );
    }

    /**
     * @throws ImportError
     */
    private function import(int $importId): ImportRecord
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);

        if (! $import->state->canUndo()) {
            ImportError::raise(ImportIssue::CannotUndo);
        }

        // The work list goes away when a newer version is imported, even if that one is undone.
        if ($this->imports->latest($import->documentId)?->id !== $import->id || $this->items->count($importId) === []) {
            ImportError::raise(ImportIssue::NotLast);
        }

        return $import;
    }

    private function work(ImportRecord $import, bool $withEdited, Budget $budget): Progress
    {
        $this->imports->setState($import->id, ImportState::Undoing);

        do {
            $item = $this->items->nextToUndo($import->id);

            if ($item === null) {
                return $this->finish($import);
            }

            $this->item($import, $item, $withEdited);
        } while (! $budget->isSpent());

        return $this->runner->progress($import->id);
    }

    private function item(ImportRecord $import, ItemRecord $item, bool $withEdited): void
    {
        $id = $item->objectId;

        // Never created, or removed by hand already.
        if ($item->state === ItemState::Waiting || ! $this->pages->exists($id)) {
            if ($item->backup === [] && $item->state !== ItemState::Waiting) {
                $this->documents->deletePage($id);
            }

            $this->items->move($item, ItemState::Undone, $id);

            return;
        }

        // Children go first, so what is left under the page is somebody's work.
        if (($item->backup === [] && $this->pages->hasChildren($id)) || (! $withEdited && $this->isEdited($item))) {
            $this->items->move($item, ItemState::Skipped, $id);

            return;
        }

        if ($item->backup === []) {
            if (! wp_trash_post($id) instanceof \WP_Post) {
                $this->logger->warning('A page could not be moved to the trash.', ['import' => $import->id, 'page' => $id]);
                $this->items->move($item, ItemState::Skipped, $id);

                return;
            }

            $this->documents->deletePage($id);
        } else {
            $this->pages->restore($id, $item->backup);
            $this->restoreRecord($id, $item->backup['record'] ?? null);
        }

        $this->items->move($item, ItemState::Undone, $id);
    }

    private function isEdited(ItemRecord $item): bool
    {
        $record = $this->documents->page($item->objectId);

        return $record !== null && $record->leftHash !== $this->pages->fullHash($item->objectId);
    }

    private function restoreRecord(int $id, mixed $record): void
    {
        if (is_array($record)) {
            $this->documents->savePage(PageRecord::fromArray($record));
        } else {
            $this->documents->deletePage($id);
        }
    }

    /** The document as it was before an update. */
    private function restoreDocument(ImportRecord $import): void
    {
        $before = $import->details['before'] ?? null;
        $retired = $import->details['retired'] ?? null;

        if (is_array($before)) {
            $this->documents->update($import->documentId, is_string($before['title'] ?? null) ? $before['title'] : '', is_array($before['settings'] ?? null) ? $before['settings'] : []);
            $this->documents->setRoot($import->documentId, is_int($before['root_id'] ?? null) ? $before['root_id'] : 0);
            $link = $this->documents->link($import->documentId);

            // The file behind the link differs from the pages again, but a check must not bring it back by itself.
            if ($link !== null) {
                $this->documents->setLink($import->documentId, $link->with(['applied' => '']));
            }
        }

        $this->documents->markMissing(array_values(array_filter(is_array($retired) ? $retired : [], is_int(...))), false);
    }

    private function finish(ImportRecord $import): Progress
    {
        $this->restoreDocument($import);
        $this->folder->delete($import->workFile);
        $this->imports->forgetFile($import->id);
        $this->imports->setState($import->id, ImportState::Undone);
        $progress = $this->runner->progress($import->id);

        if ($this->documents->countPages($import->documentId) === 0) {
            $this->documents->forget($import->documentId);
        }

        $this->logger->info('Import undone.', ['import' => $import->id]);
        PublicHooks::action(PublicHooks::IMPORT_UNDONE, $import->documentId);

        return $progress;
    }
}
