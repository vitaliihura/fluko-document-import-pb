<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Link\CheckPeriod;
use Fluko\DocImport\Domain\Link\DocumentLink;
use Fluko\DocImport\Domain\Link\WatchMode;

defined('ABSPATH') || exit;

/** The link a document is updated from: a check by hand and the checks by the schedule. */
final class LinkCard
{
    public static function render(int $documentId, DocumentLink $link): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Updates from the link', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint fluko-docimport__link"><a href="<?php echo esc_url($link->url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($link->url); ?></a></p>
            <form class="fluko-docimport__watch" data-docimport-watch="<?php echo esc_attr((string) $documentId); ?>">
                <div class="fluko-docimport__options">
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-docimport-period"><?php esc_html_e('Check for a new version', 'fluko-document-import'); ?></label>
                        <select class="fluko-field" id="fluko-docimport-period" name="period">
                            <?php foreach (CheckPeriod::cases() as $period) : ?>
                                <option value="<?php echo esc_attr($period->value); ?>" <?php selected($period->value, $link->period->value); ?>><?php echo esc_html(self::period($period)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-docimport-mode"><?php esc_html_e('When it has changed', 'fluko-document-import'); ?></label>
                        <select class="fluko-field" id="fluko-docimport-mode" name="mode" aria-describedby="fluko-docimport-mode-hint">
                            <?php foreach (WatchMode::cases() as $mode) : ?>
                                <option value="<?php echo esc_attr($mode->value); ?>" <?php selected($mode->value, $link->mode->value); ?>><?php echo esc_html(self::mode($mode)); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="fluko-admin__field-hint" id="fluko-docimport-mode-hint"><?php esc_html_e('Pages edited on the site keep their text.', 'fluko-document-import'); ?></p>
                    </div>
                </div>
                <?php if ($link->issue !== '') : ?>
                    <div class="fluko-admin__message fluko-admin__message--warning"><p><?php echo esc_html(self::checked($link) . ' ' . Labels::check($link->issue)); ?></p></div>
                <?php endif; ?>
                <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
                <div class="fluko-admin__message fluko-admin__message--success" role="status" data-docimport-success hidden><p></p></div>
                <div class="fluko-admin__actions">
                    <button type="submit" class="fluko-btn fluko-btn--ink" disabled><?php esc_html_e('Save', 'fluko-document-import'); ?></button>
                    <button type="button" class="fluko-btn fluko-btn--line" disabled data-docimport-check data-busy="<?php esc_attr_e('Downloading...', 'fluko-document-import'); ?>"><?php esc_html_e('Check now', 'fluko-document-import'); ?></button>
                    <?php if ($link->issue === '' && $link->checkedAt > 0) : ?>
                        <span class="fluko-admin__field-hint"><?php echo esc_html(self::checked($link)); ?></span>
                    <?php endif; ?>
                </div>
            </form>
        </section>
        <?php
    }

    private static function checked(DocumentLink $link): string
    {
        /* translators: %s: date and time. */
        return sprintf(__('Last check: %s.', 'fluko-document-import'), (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $link->checkedAt));
    }

    private static function period(CheckPeriod $period): string
    {
        return match ($period) {
            CheckPeriod::Never => __('Only by hand', 'fluko-document-import'),
            CheckPeriod::Hourly => __('Every hour', 'fluko-document-import'),
            CheckPeriod::Daily => __('Every day', 'fluko-document-import'),
            CheckPeriod::Weekly => __('Every week', 'fluko-document-import'),
        };
    }

    private static function mode(WatchMode $mode): string
    {
        return match ($mode) {
            WatchMode::UpdateAndTell => __('Update the pages and email me', 'fluko-document-import'),
            WatchMode::Update => __('Update the pages, email me only about problems', 'fluko-document-import'),
            WatchMode::Tell => __('Only email me, I will update the pages myself', 'fluko-document-import'),
        };
    }
}
