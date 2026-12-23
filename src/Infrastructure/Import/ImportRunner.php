<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\BlockMarkup;
use Fluko\DocImport\Domain\Content\NotesList;
use Fluko\DocImport\Domain\Content\PageContent;
use Fluko\DocImport\Domain\Content\PageImage;
use Fluko\DocImport\Domain\Content\Resolver;
use Fluko\DocImport\Domain\Docx\Package;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\ItemKind;
use Fluko\DocImport\Domain\Import\ItemState;
use Fluko\DocImport\Domain\Import\PageStatus;
use Fluko\DocImport\Domain\Import\Progress;
use Fluko\DocImport\Domain\Update\Change;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Extension\PublicHooks;
use Fluko\DocImport\Infrastructure\Builder\Builders;
use Fluko\DocImport\Infrastructure\Builder\PageBuilder;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Infrastructure\Storage\ItemRecord;
use Fluko\DocImport\Infrastructure\Storage\ItemRepository;
use Fluko\DocImport\Infrastructure\Storage\Transaction;
use Fluko\DocImport\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * Does the work of an import in short steps. Every item is safe to repeat,
 * so a step may be cut off at any point and the next one goes on.
 */
final class ImportRunner
{
    private const ATTEMPTS = 3;

    private ?Package $package = null;
    private ?ImportValues $values = null;

    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
        private readonly ItemRepository $items,
        private readonly PageStore $pages,
        private readonly Builders $builders,
        private readonly ImageLibrary $library,
        private readonly WorkFolder $folder,
        private readonly ImportLock $lock,
        private readonly Logger $logger,
    ) {}

    /**
     * @throws ImportError
     */
    public function step(int $importId, ?Budget $budget = null): Progress
    {
        $this->package = null;
        $this->values = null;

        return $this->lock->hold(
            $importId,
            fn(): Progress => $this->work($importId, $budget ?? new Budget()),
            fn(): Progress => $this->progress($importId, true),
        );
    }

    public function progress(int $importId, bool $isBusy = false): Progress
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);
        $count = $this->items->count($importId);
        $page = $count[ItemKind::Page->value] ?? [];
        $image = $count[ItemKind::Image->value] ?? [];

        if (in_array($import->state, [ImportState::Undoing, ImportState::Undone], true)) {
            return new Progress($import->state, ($page[ItemState::Undone->value] ?? 0) + ($page[ItemState::Skipped->value] ?? 0), array_sum($page), $isBusy);
        }

        // A page is touched for its address, for its text and for its status if it is not a draft.
        $touches = self::status($import) === PageStatus::Draft ? 2 : 3;
        $done = ($page[ItemState::Created->value] ?? 0) + 2 * ($page[ItemState::Written->value] ?? 0) + $touches * ($page[ItemState::Done->value] ?? 0)
            + ($image[ItemState::Done->value] ?? 0) + ($image[ItemState::Skipped->value] ?? 0);

        return new Progress($import->state, $done, $touches * array_sum($page) + array_sum($image), $isBusy);
    }

    /**
     * @throws ImportError
     */
    private function work(int $importId, Budget $budget): Progress
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);

        if ($import->state === ImportState::Failed) {
            $this->items->resetAttempts($importId);
        } elseif ($import->state !== ImportState::Running) {
            return $this->progress($importId);
        }

        // Told before the first page is touched.
        $this->builder($import);
        // Also marks the import as alive for the cleanup.
        $this->imports->setState($importId, ImportState::Running);
        wp_raise_memory_limit('admin');
        // Marks left in the text are for visitors, not for the one who imports.
        $isSwitched = switch_to_locale(get_locale());

        try {
            do {
                $item = $this->items->next($importId);

                if ($item === null) {
                    $this->finish($import);

                    break;
                }

                $this->item($import, $item);
            } while (! $budget->isSpent());
        } finally {
            if ($isSwitched) {
                restore_previous_locale();
            }
        }

        return $this->progress($importId);
    }

    private function item(ImportRecord $import, ItemRecord $item): void
    {
        $attempt = $this->items->countAttempt($item);

        if ($item->kind === ItemKind::Image) {
            $this->image($import, $item, $attempt);

            return;
        }

        if ($item->state === ItemState::Written) {
            $this->open($import, $item, $attempt);

            return;
        }

        if ($attempt > self::ATTEMPTS) {
            $this->fail($import, $item);
        }

        try {
            if ($item->state === ItemState::Waiting) {
                Transaction::run(fn() => $this->place($import, $item));
            } else {
                Transaction::run(fn() => $this->write($import, $item));

                if ($this->pages->exists($item->objectId)) {
                    PublicHooks::action(PublicHooks::PAGE_SAVED, $item->objectId, $import->documentId, self::change($item)->value);
                }
            }
        } catch (\Throwable $error) {
            $this->logger->error('A page of an import failed.', ['import' => $import->id, 'position' => $item->position, 'attempt' => $attempt, 'exception' => $error]);

            // The database dropped the change, the cache may still have it.
            if ($item->objectId > 0) {
                clean_post_cache($item->objectId);
            }

            if ($attempt >= self::ATTEMPTS) {
                $this->fail($import, $item);
            }
        }
    }

    /**
     * Gives a section its page: a new draft or the one it updates. Pages are
     * moved here, because the texts need the addresses of all of them.
     */
    private function place(ImportRecord $import, ItemRecord $item): void
    {
        $page = PageContent::fromArray($item->data);
        $parent = $this->parent($import, $page);
        $record = $this->pages->exists($item->objectId) ? $this->documents->page($item->objectId) : null;

        if ($record !== null) {
            $id = $record->pageId;
            $backup = $this->pages->snapshot($id) + ['record' => $record->toArray()];
            // Who moved a page by hand wants it there.
            $this->pages->move(
                $id,
                $this->pages->parent($id) === $record->parentId ? $parent : $this->pages->parent($id),
                $this->pages->order($id) === $record->order ? $page->position : $this->pages->order($id),
            );
            $this->documents->savePage($record->with([
                'position' => $page->position,
                'parentId' => $parent,
                'order' => $page->position,
                'leftHash' => $this->pages->fullHash($id),
                'isMissing' => false,
            ]));
            $this->items->move($item, ItemState::Created, $id, $backup);

            return;
        }

        $id = $this->pages->create(self::type($import), $page->title(), $page->name, $parent, $page->position, $import->userId);
        $this->documents->savePage(new PageRecord(
            $id,
            $import->documentId,
            $page->position,
            $page->source,
            $page->prefix,
            $page->name,
            (string) $this->pages->current($id)?->title,
            $page->text,
            $parent,
            $page->position,
            '',
            $this->pages->hash($id),
            '',
            $this->pages->fullHash($id),
        ));
        $this->items->move($item, ItemState::Created, $id);

        if ($page->position === 0) {
            $this->documents->setRoot($import->documentId, $id);
        }
    }

    private function write(ImportRecord $import, ItemRecord $item): void
    {
        $page = PageContent::fromArray($item->data);
        $id = $item->objectId;
        $site = $this->pages->current($id);
        $record = $this->documents->page($id);

        // Deleted by hand while the import was running.
        if ($site === null || $record === null) {
            $this->items->move($item, ItemState::Skipped, $id);

            return;
        }

        [$content, $notes] = $this->content($import, $page, $id);
        $sentHash = md5(serialize([$content, $notes]));
        $isUpdate = $item->backup !== [];
        // An import may wait for days, what people wrote meanwhile stays.
        $keepsText = $isUpdate && (self::change($item)->keepsText()
            || $site->hash !== $this->pages->hashOf($item->backup));
        $keepsTitle = $isUpdate && $site->title !== ($item->backup['title'] ?? '');

        if ($keepsText || ($sentHash === $record->sentHash && $site->hash === $record->savedHash)) {
            $keepsTitle || $this->pages->rename($id, $page->title());
        } else {
            $this->pages->write($id, $keepsTitle ? null : $page->title(), $content, $notes, $this->builder($import));
        }

        $this->documents->savePage($record->with([
            'title' => $page->source,
            'text' => $page->text,
            'sourceHash' => $page->hash,
            'leftHash' => $this->pages->fullHash($id),
        ] + ($keepsText ? [] : [
            'savedHash' => $this->pages->hash($id),
            'sentHash' => $sentHash,
        ]) + ($keepsTitle ? [] : [
            'prefix' => $page->prefix,
            'name' => $page->name,
            'shown' => (string) $this->pages->current($id)?->title,
        ])));
        $this->items->move($item, $isUpdate || self::status($import) === PageStatus::Draft ? ItemState::Done : ItemState::Written, $id);
    }

    /** The text is saved by now, so a page that cannot get its status stays a draft. */
    private function open(ImportRecord $import, ItemRecord $item, int $attempt): void
    {
        if ($attempt > self::ATTEMPTS) {
            $this->items->move($item, ItemState::Done, $item->objectId);
            $this->logger->warning('A page was left as a draft.', ['import' => $import->id, 'page' => $item->objectId]);

            return;
        }

        try {
            Transaction::run(function () use ($import, $item): void {
                $this->pages->open($item->objectId, self::status($import));
                $this->items->move($item, ItemState::Done, $item->objectId);
            });
        } catch (\Throwable $error) {
            clean_post_cache($item->objectId);
            $this->logger->warning('The status of a page could not be set.', ['import' => $import->id, 'page' => $item->objectId, 'attempt' => $attempt, 'exception' => $error]);
        }
    }

    /**
     * The text of a page with everything the site knows.
     *
     * @return array{string, list<array{id: string, content: string}>} Blocks and footnotes.
     */
    private function content(ImportRecord $import, PageContent $page, int $id): array
    {
        $this->values ??= new ImportValues($this->items->objects($import->id, ItemKind::Page), $this->items->images($import->id), $this->pages, $this->library);
        $values = $this->values;
        $content = Shortcodes::escape(Resolver::resolve($page->markup, $page->position, $values));
        $notes = array_map(static fn(array $note): array => [
            'id' => $note['id'],
            'content' => Shortcodes::escape(Resolver::resolve($note['content'], $page->position, $values)),
        ], $page->notes);
        // Builders show neither the footnotes block nor the list of pages.
        $isBuilt = self::builderId($import) !== '';
        $isList = $notes !== [] && ($isBuilt || ! $this->pages->hasFootnotes($id));
        $parts = [
            $isList ? NotesList::references($content) : $content,
            $page->listsPages ? $this->contents($import, $page->position, $id) : '',
            $isList ? NotesList::markup($notes) : ($notes === [] ? '' : '<!-- wp:footnotes /-->'),
        ];

        $content = PublicHooks::string(PublicHooks::PAGE_CONTENT, implode("\n\n", array_filter($parts)), null, $id, $import->documentId);

        return [$content, $isList ? [] : $notes];
    }

    /**
     * Links to the pages below. The block of WordPress keeps itself up to
     * date, but knows only pages, and of them only published ones.
     */
    private function contents(ImportRecord $import, int $position, int $id): string
    {
        $children = array_filter(
            $this->items->objects($import->id, ItemKind::Page),
            fn(int $childId, int $child): bool => $child !== $position && $this->pages->parent($childId) === $id,
            ARRAY_FILTER_USE_BOTH,
        );

        if (self::type($import) === 'page' && self::builderId($import) === '' && ! $this->arePrivate($import, [$id, ...$children])) {
            return '<!-- wp:page-list {"parentPageID":' . $id . '} /-->';
        }

        $items = array_map(
            // Without "Private:", which get_the_title() puts before the title.
            fn(int $child): string => BlockMarkup::block('list-item', [], '<li><a href="' . esc_url($this->pages->address($child)) . '">' . get_post($child)?->post_title . '</a></li>'),
            $children,
        );

        return $items === [] ? '' : BlockMarkup::block('list', [], '<ul class="wp-block-list">' . implode("\n\n", $items) . '</ul>');
    }

    /**
     * True when no visitor sees any of the pages after the import. One open
     * page is enough for no: its list would tell about the hidden ones.
     *
     * @param array<int> $ids
     */
    private function arePrivate(ImportRecord $import, array $ids): bool
    {
        $isPrivate = static fn(int $id): bool => match (get_post_status($id)) {
            'private' => true,
            'draft' => self::status($import) === PageStatus::Private,
            default => false,
        };

        return array_filter($ids, static fn(int $id): bool => ! $isPrivate($id)) === [];
    }

    private static function change(ItemRecord $item): Change
    {
        return Change::tryFrom(is_string($item->data['change'] ?? null) ? $item->data['change'] : '') ?? Change::Added;
    }

    private static function status(ImportRecord $import): PageStatus
    {
        return PageStatus::tryFrom(is_string($import->details['status'] ?? null) ? $import->details['status'] : '') ?? PageStatus::Draft;
    }

    private static function type(ImportRecord $import): string
    {
        return is_string($import->details['type'] ?? null) ? $import->details['type'] : 'page';
    }

    private static function builderId(ImportRecord $import): string
    {
        return is_string($import->details['builder'] ?? null) ? $import->details['builder'] : '';
    }

    /**
     * @throws ImportError
     */
    private function builder(ImportRecord $import): ?PageBuilder
    {
        $id = self::builderId($import);

        return $id === '' ? null : $this->builders->find($id) ?? ImportError::raise(ImportIssue::NoBuilder);
    }

    /** A picture never stops an import: without it the page still makes sense. */
    private function image(ImportRecord $import, ItemRecord $item, int $attempt): void
    {
        if ($attempt > self::ATTEMPTS) {
            // Without smaller sizes the picture still works, without a file it does not.
            $this->items->move($item, $item->objectId > 0 ? ItemState::Done : ItemState::Skipped, $item->objectId);
            $this->logger->warning('A picture was not saved completely.', ['import' => $import->id, 'position' => $item->position]);

            return;
        }

        try {
            if ($item->state === ItemState::Created) {
                $this->library->makeSizes($item->objectId);
                $this->items->move($item, ItemState::Done, $item->objectId);

                return;
            }

            $string = static fn(string $key): string => is_string($item->data[$key] ?? null) ? $item->data[$key] : '';
            $position = is_int($item->data['position'] ?? null) ? $item->data['position'] : 0;
            $this->package ??= Package::open($this->folder->path($import->workFile));
            $id = $this->library->add(
                $this->package,
                new PageImage($string('key'), $string('part'), $string('type'), $string('alt'), $position),
                $this->documents->find($import->documentId)['title'] ?? '',
                $this->items->objects($import->id, ItemKind::Page)[$position] ?? 0,
                $import->userId,
            );
            $this->items->move($item, $id === null ? ItemState::Skipped : ItemState::Created, $id ?? 0);
        } catch (\Throwable $error) {
            $this->logger->warning('A picture could not be saved.', ['import' => $import->id, 'position' => $item->position, 'attempt' => $attempt, 'exception' => $error]);
        }
    }

    private function parent(ImportRecord $import, PageContent $page): int
    {
        if ($page->parent === null) {
            return is_int($import->details['parent'] ?? null) ? $import->details['parent'] : 0;
        }

        return $this->items->objects($import->id, ItemKind::Page)[$page->parent] ?? 0;
    }

    private function finish(ImportRecord $import): void
    {
        $this->items->dropData($import->id);
        $this->items->dropBackups($import->documentId, $import->id);
        $this->folder->delete($import->workFile);
        $this->imports->forgetFile($import->id);
        $this->imports->setState($import->id, ImportState::Done);
        $this->logger->info('Import finished.', ['import' => $import->id]);
        PublicHooks::action(PublicHooks::IMPORT_FINISHED, $import->documentId, array_values($this->items->objects($import->id, ItemKind::Page)));
    }

    /**
     * @throws ImportError
     */
    private function fail(ImportRecord $import, ItemRecord $item): never
    {
        $this->imports->setState($import->id, ImportState::Failed);
        $this->logger->error('Import stopped.', ['import' => $import->id, 'position' => $item->position]);

        ImportError::raise(ImportIssue::PageFailed);
    }
}
