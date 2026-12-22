<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/** The first screen: upload a file, go on with an unfinished one, open a document. */
final class DocumentsTab
{
    private const PER_PAGE = 20;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly DocumentRepository $documents,
        private readonly ImportRepository $imports,
    ) {}

    public function render(): void
    {
        $this->renderUpload();
        $this->renderPreviews($this->imports->previews());
        $this->renderDocuments();
    }

    private function renderUpload(): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Import a document', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Choose a file or paste a link. The next screen shows which pages it turns into, and nothing is created until you confirm.', 'fluko-document-import'); ?></p>
            <?php UploadForm::render($this->info->url()); ?>
            <noscript><p class="fluko-admin__message fluko-admin__message--warning"><?php esc_html_e('Turn on JavaScript in the browser to import documents.', 'fluko-document-import'); ?></p></noscript>
        </section>
        <?php
    }

    /**
     * @param list<ImportRecord> $previews
     */
    private function renderPreviews(array $previews): void
    {
        if ($previews === []) {
            return;
        }
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Uploaded, not imported yet', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('These files are deleted from the server after three days.', 'fluko-document-import'); ?></p>
            <ul class="fluko-checks">
                <?php foreach ($previews as $import) : ?>
                    <li data-state="off">
                        <strong><?php echo esc_html($import->fileName); ?></strong>
                        <span class="fluko-checks__action fluko-docimport__row-actions">
                            <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(add_query_arg('import', $import->id, $this->info->settingsUrl())); ?>"><?php $import->state === ImportState::Reading ? esc_html_e('Go on reading', 'fluko-document-import') : esc_html_e('Open preview', 'fluko-document-import'); ?></a>
                            <button type="button" class="fluko-btn fluko-btn--line fluko-btn--sm" disabled data-docimport-discard="<?php echo esc_attr((string) $import->id); ?>"
                                aria-label="<?php
                                /* translators: %s: file name. */
                                echo esc_attr(sprintf(__('Delete the file %s', 'fluko-document-import'), $import->fileName));
                    ?>"><?php esc_html_e('Delete', 'fluko-document-import'); ?></button>
                        </span>
                        <span class="fluko-checks__detail"><?php
                            $document = $import->documentId > 0 ? $this->documents->find($import->documentId) : null;
                    /* translators: %s: title of a document. */
                    echo esc_html(self::date($import->updatedAt) . ($document === null ? '' : '. ' . sprintf(__('New version of "%s"', 'fluko-document-import'), $document['title'])));
                    ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }

    private function renderDocuments(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the page of the list.
        $page = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $total = $this->documents->count();

        if ($total === 0) {
            return;
        }

        $page = min($page, (int) ceil($total / self::PER_PAGE));
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Documents', 'fluko-document-import'); ?></h2>
            <table class="fluko-rows fluko-rows--pairs">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Document', 'fluko-document-import'); ?></th>
                        <th><?php esc_html_e('Last import', 'fluko-document-import'); ?></th>
                        <th><?php esc_html_e('Pages', 'fluko-document-import'); ?></th>
                        <th><?php esc_html_e('Status', 'fluko-document-import'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($this->documents->list(($page - 1) * self::PER_PAGE, self::PER_PAGE) as $document) : ?>
                        <?php [$tone, $label] = self::status($document['state'], $document['pages'], $document['published']); ?>
                        <tr>
                            <td><a href="<?php echo esc_url(add_query_arg('document', $document['id'], $this->info->settingsUrl())); ?>"><?php echo esc_html($document['title']); ?></a></td>
                            <td><?php echo esc_html(self::date($document['updated'])); ?></td>
                            <td><?php echo esc_html(Labels::pages($document['pages'])); ?></td>
                            <td><span class="fluko-badge <?php echo esc_attr($tone); ?>"><?php echo esc_html($label); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php $this->renderPager($page, (int) ceil($total / self::PER_PAGE)); ?>
        </section>
        <?php
    }

    private function renderPager(int $page, int $pages): void
    {
        if ($pages < 2) {
            return;
        }
        ?>
        <nav class="fluko-pager" aria-label="<?php esc_attr_e('Pages of the list', 'fluko-document-import'); ?>">
            <span>
                <?php
                /* translators: 1: current page, 2: number of pages. */
                echo esc_html(sprintf(__('Page %1$d of %2$d', 'fluko-document-import'), $page, $pages));
        ?>
            </span>
            <span class="fluko-pager__links">
                <?php if ($page > 1) : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" rel="prev" href="<?php echo esc_url(add_query_arg('paged', $page - 1, $this->info->settingsUrl())); ?>"><?php esc_html_e('Previous', 'fluko-document-import'); ?></a>
                <?php endif; ?>
                <?php if ($page < $pages) : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" rel="next" href="<?php echo esc_url(add_query_arg('paged', $page + 1, $this->info->settingsUrl())); ?>"><?php esc_html_e('Next', 'fluko-document-import'); ?></a>
                <?php endif; ?>
            </span>
        </nav>
        <?php
    }

    /**
     * @return array{string, string} Class of the badge and its text.
     */
    private static function status(?ImportState $state, int $pages, int $published): array
    {
        return match (true) {
            $state === ImportState::Running => ['fluko-badge--warning', __('Import not finished', 'fluko-document-import')],
            $state === ImportState::Failed => ['fluko-badge--error', __('Import stopped', 'fluko-document-import')],
            $state === ImportState::Undoing => ['fluko-badge--warning', __('Undo not finished', 'fluko-document-import')],
            $published === 0 => ['', __('Drafts', 'fluko-document-import')],
            $published < $pages => ['fluko-badge--warning', __('Partly published', 'fluko-document-import')],
            default => ['fluko-badge--ok', __('Published', 'fluko-document-import')],
        };
    }

    private static function date(int $time): string
    {
        return (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }
}
