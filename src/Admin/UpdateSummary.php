<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Update\Change;
use Fluko\DocImport\Domain\Update\PagePlan;
use Fluko\DocImport\Domain\Update\PageRecord;
use Fluko\DocImport\Domain\Update\UpdatePlan;

defined('ABSPATH') || exit;

/** What an update is going to change, and the choice for pages changed in both places. */
final class UpdateSummary
{
    private const DIALOG = 'fluko-docimport-compare';

    public static function render(UpdatePlan $plan): void
    {
        $conflicts = array_filter($plan->pages, static fn(PagePlan $page): bool => $page->change === Change::Conflict);
        $unused = array_filter($plan->unused, static fn(PageRecord $record): bool => ! in_array(get_post_status($record->pageId), [false, 'trash'], true));
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('What is going to change', 'fluko-document-import'); ?></h2>
            <?php if ($plan->isAnotherDocument()) : ?>
                <div class="fluko-admin__message fluko-admin__message--warning">
                    <p><?php esc_html_e('No section of the last version was found in this file. Check that this is the right document.', 'fluko-document-import'); ?></p>
                </div>
            <?php endif; ?>
            <ul class="fluko-docimport__changes">
                <?php foreach ([Change::Updated, Change::Added, Change::Conflict, Change::Kept, Change::Same] as $change) : ?>
                    <li data-docimport-changes="<?php echo esc_attr($change->value); ?>"><b>0</b> <span><?php echo esc_html(self::describe($change)); ?></span></li>
                <?php endforeach; ?>
                <?php if ($unused !== []) : ?>
                    <li><b><?php echo esc_html(number_format_i18n(count($unused))); ?></b> <span><?php esc_html_e('No longer in the file, the pages stay on the site', 'fluko-document-import'); ?></span></li>
                <?php endif; ?>
            </ul>
            <?php if ($unused !== []) : ?>
                <?php self::renderUnused($unused); ?>
            <?php endif; ?>
        </section>
        <?php

        if ($conflicts !== []) {
            self::renderConflicts($conflicts);
        }
    }

    public static function renderBadge(PagePlan $page): void
    {
        [$tone, $text] = match (true) {
            $page->record === null && $page->isLeftOut => ['', __('Left out before', 'fluko-document-import')],
            $page->change === Change::Added => ['fluko-badge--ok', __('New', 'fluko-document-import')],
            $page->change === Change::Updated => ['fluko-badge--ok', __('Updated', 'fluko-document-import')],
            $page->change === Change::Conflict => ['fluko-badge--warning', __('Changed in both places', 'fluko-document-import')],
            $page->change === Change::Kept => ['', __('Edited on the site, stays', 'fluko-document-import')],
            default => ['', ''],
        };

        if ($text !== '') {
            printf('<span class="fluko-badge %s">%s</span>', esc_attr($tone), esc_html($text));
        }
    }

    public static function renderDialog(): void
    {
        ?>
        <dialog class="fluko-admin fluko-dialog fluko-docimport__compare" id="<?php echo esc_attr(self::DIALOG); ?>" aria-labelledby="fluko-docimport-compare-title">
            <div class="fluko-dialog__head">
                <h2 class="fluko-dialog__title" id="fluko-docimport-compare-title"></h2>
                <button type="button" class="fluko-dialog__close" data-fluko-dialog-close aria-label="<?php esc_attr_e('Close', 'fluko-document-import'); ?>">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3.5 3.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" fill="none"/></svg>
                </button>
            </div>
            <div class="fluko-dialog__body">
                <table class="fluko-docimport__diff" hidden>
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('On the site now', 'fluko-document-import'); ?></th>
                            <th scope="col"><?php esc_html_e('In the new file', 'fluko-document-import'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
                <p data-docimport-same hidden><?php esc_html_e('The text is the same in both versions, only links, pictures or formatting differ.', 'fluko-document-import'); ?></p>
                <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
            </div>
            <div class="fluko-dialog__foot">
                <button type="button" class="fluko-btn fluko-btn--line" data-docimport-take="file"><?php esc_html_e('Take from the file', 'fluko-document-import'); ?></button>
                <button type="button" class="fluko-btn fluko-btn--accent" data-docimport-take="site"><?php esc_html_e('Keep the site version', 'fluko-document-import'); ?></button>
            </div>
        </dialog>
        <?php
    }

    /**
     * @param array<PageRecord> $unused
     */
    private static function renderUnused(array $unused): void
    {
        ?>
        <details class="fluko-docimport__places">
            <summary><?php esc_html_e('Pages that are no longer in the file', 'fluko-document-import'); ?></summary>
            <ul>
                <?php foreach ($unused as $record) : ?>
                    <li><a href="<?php echo esc_url((string) get_edit_post_link($record->pageId, 'raw')); ?>"><?php echo esc_html(wp_strip_all_tags(get_the_title($record->pageId))); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </details>
        <?php
    }

    /**
     * @param array<int, PagePlan> $conflicts
     */
    private static function renderConflicts(array $conflicts): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Changed both on the site and in the file', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Choose which text to use. If you change nothing, the site version stays.', 'fluko-document-import'); ?></p>
            <ul class="fluko-docimport__conflicts">
                <?php foreach ($conflicts as $position => $page) : ?>
                    <?php $title = $page->page->title(); ?>
                    <li data-docimport-conflict="<?php echo esc_attr((string) $position); ?>">
                        <strong class="fluko-docimport__name"><?php echo esc_html($title); ?></strong>
                        <fieldset class="fluko-segment">
                            <legend class="screen-reader-text"><?php
                                /* translators: %s: title of a page. */
                                echo esc_html(sprintf(__('Text of the page "%s"', 'fluko-document-import'), $title));
                    ?></legend>
                            <label><input type="radio" name="docimport-text-<?php echo esc_attr((string) $position); ?>" value="site" checked><span><?php esc_html_e('Site', 'fluko-document-import'); ?></span></label>
                            <label><input type="radio" name="docimport-text-<?php echo esc_attr((string) $position); ?>" value="file"><span><?php esc_html_e('File', 'fluko-document-import'); ?></span></label>
                        </fieldset>
                        <button type="button" class="fluko-btn fluko-btn--line fluko-btn--sm" disabled data-docimport-compare="<?php echo esc_attr(self::DIALOG); ?>" data-busy="<?php esc_attr_e('Comparing...', 'fluko-document-import'); ?>" aria-label="<?php
                            /* translators: %s: title of a page. */
                            echo esc_attr(sprintf(__('Compare the versions of "%s"', 'fluko-document-import'), $title));
                    ?>"><?php esc_html_e('Compare', 'fluko-document-import'); ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }

    private static function describe(Change $change): string
    {
        return match ($change) {
            Change::Added => __('New, with the status chosen above', 'fluko-document-import'),
            Change::Updated => __('Updated from the file, on published pages visitors see it right away', 'fluko-document-import'),
            Change::Conflict, Change::Replaced => __('Changed both on the site and in the file', 'fluko-document-import'),
            Change::Kept => __('Edited on the site, the edits stay', 'fluko-document-import'),
            Change::Same => __('Without changes', 'fluko-document-import'),
        };
    }
}
