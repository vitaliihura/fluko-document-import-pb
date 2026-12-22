<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Update\Change;
use Fluko\DocImport\Infrastructure\Import\ImportIssue;
use Fluko\DocImport\Infrastructure\Import\ImportRunner;
use Fluko\DocImport\Infrastructure\Import\Publisher;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/** One document: the running import with its progress, or the result with the pages. */
final class DocumentScreen
{
    private const UNDO_DIALOG = 'fluko-docimport-undo';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
        private readonly ImportRunner $runner,
    ) {}

    public function render(int $id): void
    {
        $document = $this->documents->find($id);

        if ($document === null) {
            $this->renderMissing();

            return;
        }

        $import = $this->imports->latest($id);
        // After an undone update nothing is left to undo in the one before.
        $canUndo = $import !== null && $this->runner->progress($import->id)->total > 0;

        if ($import !== null && $import->state !== ImportState::Done) {
            $this->renderProgress($import, $document['title']);
        } else {
            $this->renderResult($id, $document['title'], $import, $canUndo);
        }

        if ($canUndo) {
            $this->renderUndoDialog($import);
        }
    }

    private function renderProgress(ImportRecord $import, string $title): void
    {
        $progress = $this->runner->progress($import->id);
        $isUndo = $import->state === ImportState::Undoing;
        $hint = match (true) {
            $isUndo => __('The import is being undone. Keep this page open. If you close it, the work waits and goes on when you come back.', 'fluko-document-import'),
            isset($import->details['before']) => __('The pages are being updated. Keep this page open. If you close it, the update waits and goes on when you come back.', 'fluko-document-import'),
            default => __('The pages are being created. Keep this page open. If you close it, the import waits and goes on when you come back.', 'fluko-document-import'),
        };
        ProgressCard::render(
            $import->id,
            $isUndo ? 'undo' : 'step',
            $title,
            $hint,
            $progress,
            $import->state === ImportState::Failed ? Labels::import(ImportIssue::PageFailed) : '',
            function () use ($isUndo): void {
                $isUndo || $this->renderUndoButton(__('Stop and undo', 'fluko-document-import'));
            },
        );
    }

    private function renderResult(int $id, string $title, ?ImportRecord $import, bool $canUndo): void
    {
        $pages = $this->documents->pages($id);
        _prime_post_caches(array_values($pages), false, false);
        $statuses = $this->documents->statuses($id);
        $waiting = Publisher::waiting($statuses);
        $root = $pages === [] ? 0 : $pages[array_key_first($pages)];
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__card-head">
                <div>
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($title); ?></h2>
                    <p class="fluko-admin__hint"><?php echo esc_html(self::summary(count($pages), $statuses, $import)); ?></p>
                </div>
                <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($this->info->settingsUrl()); ?>"><?php esc_html_e('All documents', 'fluko-document-import'); ?></a>
            </div>
            <?php $waiting > 0 && get_post_type($root) === 'page' && MenuWarning::render(); ?>
            <?php $this->renderChanges($import); ?>
            <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
            <div class="fluko-admin__actions">
                <?php if ($waiting > 0) : ?>
                    <button type="button" class="fluko-btn fluko-btn--accent" disabled data-docimport-publish="<?php echo esc_attr((string) $id); ?>" data-total="<?php echo esc_attr((string) $waiting); ?>" data-busy="<?php esc_attr_e('Publishing...', 'fluko-document-import'); ?>"
                        data-confirm="<?php
                        /* translators: %s: number of pages. */
                        echo esc_attr(sprintf(_n('Publish %s page? Visitors will see it right away.', 'Publish %s pages? Visitors will see them right away.', $waiting, 'fluko-document-import'), number_format_i18n($waiting)));
                    ?>"><?php
                        /* translators: %s: number of pages. */
                        echo esc_html(sprintf(__('Publish all: %s', 'fluko-document-import'), number_format_i18n($waiting)));
                    ?></button>
                <?php endif; ?>
                <?php if ($root > 0) : ?>
                    <a class="fluko-btn fluko-btn--line" href="<?php echo esc_url(self::viewUrl($root)); ?>"><?php $waiting > 0 ? esc_html_e('Preview', 'fluko-document-import') : esc_html_e('View', 'fluko-document-import'); ?></a>
                <?php endif; ?>
                <?php if ($canUndo) : ?>
                    <?php $this->renderUndoButton(__('Undo the import', 'fluko-document-import')); ?>
                <?php endif; ?>
            </div>
        </section>
        <?php
        $link = $this->documents->link($id);
        $link !== null && LinkCard::render($id, $link);
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('New version of the file', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Upload the changed document to update these pages. Addresses and edits made on the site stay, and the next screen shows every change before it happens.', 'fluko-document-import'); ?></p>
            <?php UploadForm::render($this->info->url(), $id); ?>
        </section>
        <?php
        $this->renderPages(__('Pages', 'fluko-document-import'), '', $pages);
        $this->renderPages(__('No longer in the file', 'fluko-document-import'), __('These pages came from earlier versions of the document. They stay on the site until you delete them.', 'fluko-document-import'), $this->documents->pages($id, true));
        $losses = $import->details['losses'] ?? [];
        LossList::render(is_array($losses) ? $losses : [], static fn(int $position): string => isset($pages[$position]) ? (string) get_edit_post_link($pages[$position], 'raw') : '');
    }

    /**
     * @param list<int>|array<int, int> $pages
     */
    private function renderPages(string $heading, string $hint, array $pages): void
    {
        if ($pages === []) {
            return;
        }

        $depths = [];
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php echo esc_html($heading); ?></h2>
            <?php if ($hint !== '') : ?>
                <p class="fluko-admin__hint"><?php echo esc_html($hint); ?></p>
            <?php endif; ?>
            <div class="fluko-scroll fluko-scroll--framed fluko-docimport__scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr($heading); ?>">
                <ul class="fluko-docimport__tree">
                    <?php foreach ($pages as $page) : ?>
                        <?php
                        $parent = (int) wp_get_post_parent_id($page);
                        $depth = $depths[$page] = isset($depths[$parent]) ? $depths[$parent] + 1 : 0;
                        $status = get_post_status_object((string) get_post_status($page));
                        $title = get_the_title($page);
                        ?>
                        <li class="fluko-docimport__page" style="--docimport-depth: <?php echo esc_attr((string) $depth); ?>">
                            <a class="fluko-docimport__name" href="<?php echo esc_url(self::viewUrl($page)); ?>"><?php echo esc_html(wp_strip_all_tags($title)); ?></a>
                            <span class="fluko-badge <?php echo $status?->name === 'publish' ? 'fluko-badge--ok' : ''; ?>"><?php echo esc_html((string) $status?->label); ?></span>
                            <a href="<?php echo esc_url((string) get_edit_post_link($page, 'raw')); ?>" aria-label="<?php
                                /* translators: %s: title of a page. */
                                echo esc_attr(sprintf(__('Edit the page "%s"', 'fluko-document-import'), wp_strip_all_tags($title)));
                        ?>"><?php esc_html_e('Edit', 'fluko-document-import'); ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
        <?php
    }

    /** What the last update did. */
    private function renderChanges(?ImportRecord $import): void
    {
        $changes = $import->details['changes'] ?? null;

        if (! is_array($changes)) {
            return;
        }

        $count = static fn(Change ...$kinds): int => array_sum(array_map(static fn(Change $kind): int => is_int($changes[$kind->value] ?? null) ? $changes[$kind->value] : 0, $kinds));
        ?>
        <div class="fluko-admin__message fluko-admin__message--success">
            <p><?php
            /* translators: 1, 2 and 3: numbers of pages. */
            echo esc_html(sprintf(__('Last update. New pages: %1$s, updated: %2$s, left with the text of the site: %3$s.', 'fluko-document-import'), number_format_i18n($count(Change::Added)), number_format_i18n($count(Change::Updated, Change::Replaced)), number_format_i18n($count(Change::Kept, Change::Conflict))));
        ?></p>
        </div>
        <?php
    }

    private function renderUndoButton(string $label): void
    {
        printf('<button type="button" class="fluko-btn fluko-btn--line" disabled data-docimport-undo="%s">%s</button>', esc_attr(self::UNDO_DIALOG), esc_html($label));
    }

    private function renderUndoDialog(ImportRecord $import): void
    {
        ?>
        <dialog class="fluko-admin fluko-dialog" id="<?php echo esc_attr(self::UNDO_DIALOG); ?>" aria-labelledby="fluko-docimport-undo-title" data-import="<?php echo esc_attr((string) $import->id); ?>">
            <div class="fluko-dialog__head">
                <h2 class="fluko-dialog__title" id="fluko-docimport-undo-title"><?php esc_html_e('Undo the import?', 'fluko-document-import'); ?></h2>
                <button type="button" class="fluko-dialog__close" data-fluko-dialog-close aria-label="<?php esc_attr_e('Close', 'fluko-document-import'); ?>">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3.5 3.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" fill="none"/></svg>
                </button>
            </div>
            <div class="fluko-dialog__body">
                <ul class="fluko-docimport__summary">
                    <li data-count="trash" hidden><?php
                        /* translators: %s: number of pages. */
                        self::renderCount(__('Pages that move to the trash: %s', 'fluko-document-import'));
        ?></li>
                    <li data-count="forever" hidden><?php
            /* translators: %s: number of pages. */
            self::renderCount(__('Pages deleted for good, because this site has no trash: %s', 'fluko-document-import'));
        ?></li>
                    <li data-count="restore" hidden><?php
            /* translators: %s: number of pages. */
            self::renderCount(__('Pages that get their old text back: %s', 'fluko-document-import'));
        ?></li>
                    <li data-count="published" hidden><?php
            /* translators: %s: number of pages. */
            self::renderCount(__('Visitors can see now: %s of them', 'fluko-document-import'));
        ?></li>
                    <li data-count="children" hidden><?php
            /* translators: %s: number of pages. */
            self::renderCount(__('Pages that stay, because other pages are under them: %s', 'fluko-document-import'));
        ?></li>
                    <li data-count="edited" hidden><?php
            /* translators: %s: number of pages. */
            self::renderCount(__('Pages changed after the import, they stay: %s', 'fluko-document-import'));
        ?></li>
                </ul>
                <label class="fluko-check" data-docimport-edited hidden>
                    <input type="checkbox" class="fluko-check__input">
                    <span><?php esc_html_e('Undo the changed pages too, the changes will be lost', 'fluko-document-import'); ?></span>
                </label>
                <p class="fluko-admin__field-hint"><?php esc_html_e('Pictures stay in the media library.', 'fluko-document-import'); ?></p>
                <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
            </div>
            <div class="fluko-dialog__foot">
                <button type="button" class="fluko-btn fluko-btn--line" data-fluko-dialog-close><?php esc_html_e('Keep the pages', 'fluko-document-import'); ?></button>
                <button type="button" class="fluko-btn fluko-btn--accent" data-docimport-undo-confirm data-busy="<?php esc_attr_e('Undoing...', 'fluko-document-import'); ?>"><?php esc_html_e('Undo the import', 'fluko-document-import'); ?></button>
            </div>
        </dialog>
        <?php
    }

    /** @param string $text Sentence with a place for the number. */
    private static function renderCount(string $text): void
    {
        echo wp_kses(sprintf(esc_html($text), '<b></b>'), ['b' => []]);
    }

    private function renderMissing(): void
    {
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__empty">
                <p><?php esc_html_e('This document is not in the list any more.', 'fluko-document-import'); ?></p>
                <a class="fluko-btn fluko-btn--line" href="<?php echo esc_url($this->info->settingsUrl()); ?>"><?php esc_html_e('All documents', 'fluko-document-import'); ?></a>
            </div>
        </section>
        <?php
    }

    /**
     * @param array<string, int> $statuses Number of pages by status.
     */
    private static function summary(int $pages, array $statuses, ?ImportRecord $import): string
    {
        $parts = [Labels::pages($pages)];

        foreach (array_diff_key($statuses, ['publish' => 0]) as $status => $count) {
            $parts[] = (get_post_status_object($status)->label ?? $status) . ': ' . number_format_i18n($count);
        }

        if ($import !== null) {
            $parts[] = $import->fileName;
            $parts[] = (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $import->updatedAt);
        }

        return implode(', ', $parts);
    }

    private static function viewUrl(int $id): string
    {
        // A private page has its address already, those who may see it open it there.
        return (string) (in_array(get_post_status($id), ['publish', 'private'], true) ? get_permalink($id) : get_preview_post_link($id));
    }
}
