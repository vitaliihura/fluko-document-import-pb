<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\PageStatus;
use Fluko\DocImport\Domain\Update\UpdatePlan;
use Fluko\DocImport\Infrastructure\Builder\Builders;
use Fluko\DocImport\Infrastructure\Builder\PageBuilder;
use Fluko\DocImport\Infrastructure\Import\ContentTypes;
use Fluko\DocImport\Infrastructure\Import\Source;
use Fluko\DocImport\Infrastructure\Import\FileReading;
use Fluko\DocImport\Infrastructure\Import\SourceReader;
use Fluko\DocImport\Infrastructure\Import\UpdatePlanner;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Kernel\Log\Logger;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/** Shows the pages a file turns into and collects the choices before the import. */
final class PreviewScreen
{
    /** One or two bold lines are more likely a warning than headings. */
    private const BOLD_LINES = 3;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly FileReading $reading,
        private readonly SourceReader $reader,
        private readonly UpdatePlanner $planner,
        private readonly DocumentRepository $documents,
        private readonly Builders $builders,
        private readonly Logger $logger,
    ) {}

    public function render(ImportRecord $import): void
    {
        if ($import->state === ImportState::Reading) {
            ProgressCard::render(
                $import->id,
                'read',
                $import->fileName,
                __('The file is being read. Keep this page open. If you close it, the reading waits and goes on when you come back.', 'fluko-document-import'),
                $this->reading->progress($import),
                '',
                static fn() => self::renderCancel($import->id),
            );

            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only choices, the import itself goes through REST.
        $level = isset($_GET['level']) ? min(9, absint($_GET['level'])) : null;
        $withBold = isset($_GET['bold']) ? (bool) absint($_GET['bold']) : null;
        $type = isset($_GET['type']) ? sanitize_key(wp_unslash($_GET['type'])) : 'page';
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $builder = isset($_GET['builder']) ? sanitize_key(wp_unslash($_GET['builder'])) : '';
        // phpcs:enable
        $document = $import->documentId > 0 ? $this->documents->find($import->documentId) : null;
        $settings = $document['settings'] ?? [];

        // A new version is split the way the last one was.
        if ($level === null && $withBold === null && is_int($settings['level'] ?? null)) {
            $level = $settings['level'];
        }

        $withBold ??= ($settings['bold'] ?? null) === true;
        $withNumbers = ($settings['numbers'] ?? null) !== false;
        // An update starts from the last choice, new chapters usually go the same way.
        $status = PageStatus::tryFrom($status) ?? PageStatus::tryFrom(is_string($settings['status'] ?? null) ? $settings['status'] : '') ?? PageStatus::Draft;
        $types = ContentTypes::available();
        $type = isset($types[$type]) ? $type : (string) (array_key_first($types) ?? 'page');
        // An update keeps the type.
        $type = $document === null ? $type : (string) (get_post_type($document['root_id']) ?: 'page');

        try {
            $source = $this->reader->read($import->workFile, $document === null ? $import->fileName : $this->planner->title($document), $level, $withBold);
            $plan = $document === null ? null : $this->planner->plan($document, $source, new ImportOptions($source->level, $withNumbers, $withBold));
        } catch (DocumentError $error) {
            $this->renderError(Labels::document($error->issue));

            return;
        } catch (\Throwable $error) {
            $this->logger->error('The preview of a document failed.', ['import' => $import->id, 'exception' => $error]);
            $this->renderError(__('The preview could not be shown. The reason is in the plugin log on the Diagnostics tab.', 'fluko-document-import'));

            return;
        }

        $losses = $source->losses();
        ?>
        <form class="fluko-admin__stack" data-docimport-preview="<?php echo esc_attr((string) $import->id); ?>"
            data-type="<?php echo esc_attr($type); ?>"
            data-leave="<?php esc_attr_e('Your changes to the list of pages will be lost. Go on?', 'fluko-document-import'); ?>">
            <?php
            $this->renderOptions($import, $document['title'] ?? '', $source, $withBold, $withNumbers, $types, $type, $status, $builder);

        if ($plan !== null) {
            UpdateSummary::render($plan);
        }

        $this->renderTree($source, $losses, $plan);
        LossList::render($losses);
        ?>
            <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
            <div class="fluko-admin__savebar">
                <span class="fluko-status fluko-status--ok" role="status"><?php
                /* translators: %s: number of pages. */
                echo wp_kses(sprintf($plan === null ? __('Pages to create: %s', 'fluko-document-import') : __('Pages in the document: %s', 'fluko-document-import'), '<b data-docimport-count>' . esc_html(number_format_i18n(count($source->sections))) . '</b>'), ['b' => ['data-docimport-count' => true]]);
        ?></span>
                <span class="fluko-docimport__row-actions">
                    <?php self::renderCancel($import->id); ?>
                    <button type="submit" class="fluko-btn fluko-btn--accent" disabled data-busy="<?php esc_attr_e('Preparing...', 'fluko-document-import'); ?>"><?php $plan === null ? esc_html_e('Create pages', 'fluko-document-import') : esc_html_e('Update pages', 'fluko-document-import'); ?></button>
                </span>
            </div>
        </form>
        <?php
        if ($plan !== null) {
            UpdateSummary::renderDialog();
        }
    }

    /**
     * @param string                       $document Title of the document to update, empty for a new one.
     * @param array<string, \WP_Post_Type> $types
     */
    private function renderOptions(ImportRecord $import, string $document, Source $source, bool $withBold, bool $withNumbers, array $types, string $type, PageStatus $status, string $builder): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php echo esc_html($import->fileName); ?></h2>
            <p class="fluko-admin__hint"><?php
                /* translators: %s: title of a document. */
                echo esc_html($document === '' ? __('Choose how to split the document and where to put it.', 'fluko-document-import') : sprintf(__('New version of "%s". The document is split the same way as the last time.', 'fluko-document-import'), $document));
        ?></p>
            <div class="fluko-docimport__options">
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-docimport-level"><?php esc_html_e('Start a new page at', 'fluko-document-import'); ?></label>
                    <select class="fluko-field" id="fluko-docimport-level" name="level" data-docimport-reload>
                        <?php foreach (SourceReader::pagesByLevel($source->document) as $level => $pages) : ?>
                            <option value="<?php echo esc_attr((string) $level); ?>" <?php selected($level, $source->level); ?>><?php echo esc_html(self::level($level) . ' (' . Labels::pages($pages) . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($document === '' && count($types) > 1) : ?>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-docimport-type"><?php esc_html_e('Create as', 'fluko-document-import'); ?></label>
                        <select class="fluko-field" id="fluko-docimport-type" name="type" data-docimport-reload>
                            <?php foreach ($types as $name => $object) : ?>
                                <option value="<?php echo esc_attr($name); ?>" <?php selected($name, $type); ?>><?php echo esc_html($object->labels->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php $document === '' && $this->renderParent($type); ?>
                <?php self::renderStatus($status, $document === ''); ?>
                <?php $document === '' && self::renderBuilder($this->builders->available($type), $builder); ?>
            </div>
            <?php MenuWarning::render($status !== PageStatus::Published || $type !== 'page'); ?>
            <?php if ($source->hasNumbers() || $source->boldLines >= self::BOLD_LINES) : ?>
                <div class="fluko-docimport__checks">
                    <?php if ($source->hasNumbers()) : ?>
                        <label class="fluko-check">
                            <input type="checkbox" class="fluko-check__input" name="numbers" value="1" <?php checked($withNumbers); ?>>
                            <span><?php esc_html_e('Keep the numbers of headings in page titles', 'fluko-document-import'); ?></span>
                        </label>
                    <?php endif; ?>
                    <?php if ($source->boldLines >= self::BOLD_LINES) : ?>
                        <label class="fluko-check">
                            <input type="checkbox" class="fluko-check__input" name="bold" value="1" data-docimport-reload <?php checked($withBold); ?>>
                            <span><?php
                            /* translators: %s: number of lines. */
                            echo esc_html(sprintf(__('Treat short bold lines as headings (found: %s)', 'fluko-document-import'), number_format_i18n($source->boldLines)));
                        ?></span>
                        </label>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /** The names are those of WordPress, the line below says who sees the pages. */
    private static function renderStatus(PageStatus $current, bool $isNew): void
    {
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="fluko-docimport-status"><?php $isNew ? esc_html_e('Status of the pages', 'fluko-document-import') : esc_html_e('Status of new pages', 'fluko-document-import'); ?></label>
            <select class="fluko-field" id="fluko-docimport-status" name="status" aria-describedby="fluko-docimport-status-hint">
                <?php foreach (PageStatus::cases() as $status) : ?>
                    <option value="<?php echo esc_attr($status->value); ?>" data-hint="<?php echo esc_attr(self::audience($status)); ?>" <?php selected($status->value, $current->value); ?>><?php echo esc_html((string) get_post_status_object($status->value)?->label); ?></option>
                <?php endforeach; ?>
            </select>
            <p class="fluko-admin__field-hint" id="fluko-docimport-status-hint" aria-live="polite"><?php echo esc_html(self::audience($current)); ?></p>
        </div>
        <?php
    }

    /**
     * Nothing to choose from without a builder on the site.
     *
     * @param array<string, PageBuilder> $builders
     */
    private static function renderBuilder(array $builders, string $current): void
    {
        if ($builders === []) {
            return;
        }

        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="fluko-docimport-builder"><?php esc_html_e('Edit the pages in', 'fluko-document-import'); ?></label>
            <select class="fluko-field" id="fluko-docimport-builder" name="builder" aria-describedby="fluko-docimport-builder-hint">
                <option value=""><?php esc_html_e('WordPress editor', 'fluko-document-import'); ?></option>
                <?php foreach ($builders as $builder) : ?>
                    <option value="<?php echo esc_attr($builder->id); ?>" <?php selected($builder->id, $current); ?>><?php echo esc_html($builder->label); ?></option>
                <?php endforeach; ?>
            </select>
            <p class="fluko-admin__field-hint" id="fluko-docimport-builder-hint"><?php esc_html_e('New versions of the file keep this choice.', 'fluko-document-import'); ?></p>
        </div>
        <?php
    }

    private static function audience(PageStatus $status): string
    {
        return match ($status) {
            PageStatus::Draft => __('Hidden from visitors until you publish them.', 'fluko-document-import'),
            PageStatus::Pending => __('Waiting for review, hidden from visitors.', 'fluko-document-import'),
            PageStatus::Private => __('Only administrators and editors see them.', 'fluko-document-import'),
            PageStatus::Published => __('Open to visitors once all pages are ready.', 'fluko-document-import'),
        };
    }

    private function renderParent(string $type): void
    {
        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- returned, not printed.
        $select = wp_dropdown_pages([
            'post_type' => $type,
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'name' => 'parent',
            'id' => 'fluko-docimport-parent',
            'class' => 'fluko-field',
            'show_option_none' => esc_html__('No parent, at the top level', 'fluko-document-import'),
            'option_none_value' => '0',
            'echo' => false,
        ]);
        // phpcs:enable

        // Empty when the site has no pages of this type yet.
        if ($select === '') {
            return;
        }
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="fluko-docimport-parent"><?php esc_html_e('Put under', 'fluko-document-import'); ?></label>
            <?php echo $select; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup of WordPress, escaped there.?>
        </div>
        <?php
    }

    /**
     * @param list<array{kind: string, section: string, sample: string, position: int}> $losses
     */
    private function renderTree(Source $source, array $losses, ?UpdatePlan $plan): void
    {
        $count = array_count_values(array_column(array_filter($losses, static fn(array $loss): bool => LossKind::from($loss['kind'])->needsCheck()), 'position'));
        $depths = [];
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Pages', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php $plan === null
                ? esc_html_e('Untick a page to leave it out with everything under it. Titles can be changed right here.', 'fluko-document-import')
                : esc_html_e('Untick a page to leave it out with everything under it. If it is on the site already, it stays there as it is.', 'fluko-document-import'); ?></p>
            <div class="fluko-scroll fluko-scroll--framed fluko-docimport__scroll">
                <ul class="fluko-docimport__tree">
                    <?php foreach ($source->sections as $section) : ?>
                        <?php
                        $depth = $depths[$section->position] = $section->parent === null ? 0 : $depths[$section->parent] + 1;
                        /* translators: %s: title of a page. */
                        $label = sprintf(__('Title of the page "%s"', 'fluko-document-import'), $section->title);
                        $planned = $plan->pages[$section->position] ?? null;
                        // A title given on the site may have no number any more.
                        $number = $planned === null || $planned->page->prefix !== '' || $planned->page->name === $section->title ? $section->number : '';
                        ?>
                        <li class="fluko-docimport__page" style="--docimport-depth: <?php echo esc_attr((string) $depth); ?>" data-docimport-page="<?php echo esc_attr((string) $section->position); ?>" data-parent="<?php echo esc_attr((string) ($section->parent ?? '')); ?>" data-change="<?php echo esc_attr($planned->change->value ?? ''); ?>">
                            <?php if ($section->parent === null) : ?>
                                <span class="fluko-docimport__root" aria-hidden="true"></span>
                            <?php else : ?>
                                <label class="fluko-check">
                                    <input type="checkbox" class="fluko-check__input" <?php checked($planned === null || ! $planned->isLeftOut); ?> data-docimport-keep>
                                    <span class="screen-reader-text"><?php
                                        /* translators: %s: title of a page. */
                                        echo esc_html(sprintf(__('Import the page "%s"', 'fluko-document-import'), $section->title));
                                ?></span>
                                </label>
                            <?php endif; ?>
                            <?php if ($number !== '') : ?>
                                <span class="fluko-docimport__number"><?php echo esc_html($number); ?></span>
                            <?php endif; ?>
                            <input type="text" class="fluko-field fluko-field--sm" value="<?php echo esc_attr($planned->page->name ?? $section->title); ?>" aria-label="<?php echo esc_attr($label); ?>" data-docimport-title>
                            <?php if ($planned !== null) : ?>
                                <?php UpdateSummary::renderBadge($planned); ?>
                            <?php elseif (isset($count[$section->position])) : ?>
                                <span class="fluko-badge fluko-badge--warning"><?php
                                    /* translators: %s: number of places to check by hand. */
                                    echo esc_html(sprintf(__('To check: %s', 'fluko-document-import'), number_format_i18n($count[$section->position])));
                                ?></span>
                            <?php elseif (! $section->hasContent()) : ?>
                                <span class="fluko-badge"><?php esc_html_e('Only a list of pages', 'fluko-document-import'); ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
        <?php
    }

    private static function renderCancel(int $id): void
    {
        printf('<button type="button" class="fluko-btn fluko-btn--line" disabled data-docimport-discard="%d">%s</button>', absint($id), esc_html__('Cancel', 'fluko-document-import'));
    }

    private function renderError(string $text): void
    {
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__message fluko-admin__message--error" role="alert"><p><?php echo esc_html($text); ?></p></div>
            <div class="fluko-admin__actions">
                <a class="fluko-btn fluko-btn--line" href="<?php echo esc_url($this->info->settingsUrl()); ?>"><?php esc_html_e('Back to the documents', 'fluko-document-import'); ?></a>
            </div>
        </section>
        <?php
    }

    private static function level(int $level): string
    {
        return match ($level) {
            0 => __('Do not split', 'fluko-document-import'),
            1 => __('Heading 1', 'fluko-document-import'),
            /* translators: %d: level of a heading, 2 to 9. */
            default => sprintf(__('Headings 1 to %d', 'fluko-document-import'), $level),
        };
    }
}
