<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\TreeEdits;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\PageStatus;
use Fluko\DocImport\Domain\Link\DocumentLink;
use Fluko\DocImport\Domain\Link\WatchMode;
use Fluko\DocImport\Domain\Update\Change;
use Fluko\DocImport\Domain\Update\PagePlan;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Domain\Update\UpdatePlan;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\Hooks;
use Fluko\DocImport\Kernel\Log\Logger;
use Fluko\DocImport\Kernel\Module;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Updates documents from their links by the schedule. The work goes in the
 * same short steps as in the browser, a run that was cut off is continued by
 * the next one.
 */
final class LinkWatch implements Module
{
    public const HOOK = 'fluko_docimport_watch';

    private const SECONDS = 20;
    /** One run keeps a document for itself this long. */
    private const CLAIM = 10 * MINUTE_IN_SECONDS;
    /** A site that did not answer once is not worth a letter. */
    private const FAILURES = 3;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly PluginInfo $info,
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
        private readonly LinkDownloader $downloader,
        private readonly ImportStarter $starter,
        private readonly FileReading $reading,
        private readonly SourceReader $reader,
        private readonly UpdatePlanner $planner,
        private readonly ImportRunner $runner,
        private readonly LinkMail $mail,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        $this->hooks->action(self::HOOK, function (): void {
            $this->run();
        });
    }

    /** The event exists only while some document needs it. */
    public function schedule(): void
    {
        if (! $this->documents->isAnyWatched()) {
            wp_unschedule_hook(self::HOOK);
        } elseif (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK);
        }
    }

    public function run(?Budget $budget = null): void
    {
        $budget ??= new Budget(self::SECONDS);
        $user = get_current_user_id();

        try {
            // On a site short of memory the budget is spent from the start, one step is made anyway.
            do {
                $id = $this->documents->takeDue(self::CLAIM);
                $id === null || $this->check($id, $budget);
            } while ($id !== null && ! $budget->isSpent());
        } finally {
            wp_set_current_user($user);
        }

        if ($this->documents->hasDue()) {
            // Another argument: WordPress refuses a second event of the same kind too close to the first.
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::HOOK, ['rest']);
        }
    }

    private function check(int $id, Budget $budget): void
    {
        $link = $this->documents->link($id);

        if ($link === null) {
            return;
        }

        try {
            // Texts are filtered by the rights of the user, so they must be the rights of a real one.
            if (! user_can($link->userId, $this->info->capability)) {
                ImportError::raise(ImportIssue::NoUser);
            }

            wp_set_current_user($link->userId);
            $import = $link->importId > 0 ? $this->imports->find($link->importId) : null;

            if ($import === null) {
                if (! $this->imports->areFinished($id)) {
                    ImportError::raise(ImportIssue::Unfinished);
                }

                $file = $this->downloader->fetch($link->url);

                if ($file->mark === $link->seen) {
                    $this->starter->drop($file->workFile);
                    $this->finish($id, $link);

                    return;
                }

                $this->dropOldPreviews($id);
                $importId = $this->starter->add($file->workFile, $file->name, $link->userId, $id, ['link' => $link->url, 'mark' => $file->mark, 'isWatch' => true]);
                $link = $link->with(['importId' => $importId, 'seen' => $file->mark]);
                $this->documents->setLink($id, $link);
                $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);
            }

            if ($this->goOn($id, $link, $import, $budget)) {
                return;
            }

            // The rest of the work comes first in the next run.
            $this->documents->setLink($id, $this->documents->link($id) ?? $link, time());
        } catch (DocumentError | ImportError $error) {
            $this->fail($id, $link, $error);
        } catch (\Throwable $error) {
            $this->logger->error('A check of a link failed.', ['document' => $id, 'exception' => $error]);
            $this->fail($id, $link, null);
        }
    }

    /**
     * @return bool True when there is nothing left to do.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    private function goOn(int $id, DocumentLink $link, ImportRecord $import, Budget $budget): bool
    {
        $state = $import->state;
        $isFirst = true;

        while ($state === ImportState::Reading && ($isFirst || ! $budget->isSpent())) {
            $state = $this->reading->step($import->id, $budget)->state;
            $isFirst = false;
        }

        if ($state === ImportState::Preview) {
            $state = $this->decide($id, $link, $import);

            if ($state === null) {
                return true;
            }
        }

        while (in_array($state, [ImportState::Running, ImportState::Failed], true) && ($isFirst || ! $budget->isSpent())) {
            $state = $this->runner->step($import->id, $budget)->state;
            $isFirst = false;
        }

        if ($state === ImportState::Done) {
            $link = $this->finish($id, $this->documents->link($id) ?? $link);
            $changes = $this->imports->find($import->id)->details['changes'] ?? [];
            $changes = array_map(intval(...), is_array($changes) ? $changes : []);

            // A page changed in both places needs a person, whatever the settings are.
            if ($link->mode === WatchMode::UpdateAndTell || ($changes[Change::Conflict->value] ?? 0) > 0) {
                $this->mail->updated($id, $link, $changes);
            }

            return true;
        }

        // Undone by a person in the meantime.
        if (in_array($state, [ImportState::Undoing, ImportState::Undone], true)) {
            $this->finish($id, $link);

            return true;
        }

        return false;
    }

    /**
     * What to do with a file that has been read.
     *
     * @return ImportState|null Null when nothing is left to do.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    private function decide(int $id, DocumentLink $link, ImportRecord $import): ?ImportState
    {
        $document = $this->documents->find($id) ?? ImportError::raise(ImportIssue::NotFound);
        $settings = $document['settings'];
        $level = is_int($settings['level'] ?? null) ? $settings['level'] : 0;
        $withNumbers = ($settings['numbers'] ?? null) !== false;
        $withBold = ($settings['bold'] ?? null) === true;
        $status = PageStatus::tryFrom(is_string($settings['status'] ?? null) ? $settings['status'] : '') ?? PageStatus::Draft;
        $source = $this->reader->read($import->workFile, $this->planner->title($document), $level, $withBold);
        $plan = $this->planner->plan($document, $source, new ImportOptions($level, $withNumbers, $withBold));

        if (! self::hasChanges($plan)) {
            $this->starter->discard($import->id);
            $this->finish($id, $link->with(['applied' => $link->seen]));

            return null;
        }

        // Another document behind the same link would replace all pages at once.
        if ($link->mode === WatchMode::Tell || $plan->isAnotherDocument()) {
            $this->mail->waiting($id, $this->finish($id, $link), $import->id);

            return null;
        }

        $skipped = array_fill_keys(array_keys(array_filter($plan->pages, static fn(PagePlan $page): bool => $page->isLeftOut)), true);
        $this->starter->start($import->id, new ImportOptions($level, $withNumbers, $withBold, edits: new TreeEdits($skipped), status: $status));

        return ImportState::Running;
    }

    private static function hasChanges(UpdatePlan $plan): bool
    {
        foreach ($plan->pages as $page) {
            if (! $page->isLeftOut && in_array($page->change, [Change::Added, Change::Updated, Change::Conflict], true)) {
                return true;
            }
        }

        return array_filter($plan->unused, static fn(PageRecord $record): bool => ! $record->isMissing) !== [];
    }

    /** A version nobody has looked at gives way to the newer one. */
    private function dropOldPreviews(int $id): void
    {
        foreach ($this->imports->previews() as $preview) {
            if ($preview->documentId === $id && ($preview->details['isWatch'] ?? false) === true) {
                $this->starter->discard($preview->id);
            }
        }
    }

    private function finish(int $id, DocumentLink $link): DocumentLink
    {
        $link = $link->with(['checkedAt' => time(), 'issue' => '', 'failures' => 0, 'importId' => 0]);
        $this->documents->setLink($id, $link);

        return $link;
    }

    private function fail(int $id, DocumentLink $link, DocumentError|ImportError|null $error): void
    {
        $import = $link->importId > 0 ? $this->imports->find($link->importId) : null;
        // A file that was read halfway or pages written halfway wait for the next check.
        $isWaiting = $import !== null && in_array($import->state, [ImportState::Reading, ImportState::Running, ImportState::Failed], true);
        $failed = $link->with([
            'checkedAt' => time(),
            'issue' => $error->issue->value ?? 'failed',
            'failures' => $link->failures + 1,
            'importId' => $isWaiting ? $link->importId : 0,
            // The file was not dealt with, so the same one is taken again.
            'seen' => $isWaiting || $link->importId === 0 ? $link->seen : $link->applied,
        ]);
        $this->documents->setLink($id, $failed);

        if ($failed->failures === self::FAILURES) {
            $this->mail->failed($id, $failed);
        }
    }
}
