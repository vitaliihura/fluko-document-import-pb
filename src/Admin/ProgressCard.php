<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Import\Progress;

defined('ABSPATH') || exit;

/** Work that goes on in short requests while the page is open. */
final class ProgressCard
{
    /**
     * @param string           $action Last part of the address of the request.
     * @param string           $error  Why the work has stopped, empty when it goes on by itself.
     * @param callable(): void $button The way out next to "Continue".
     */
    public static function render(int $importId, string $action, string $title, string $hint, Progress $progress, string $error, callable $button): void
    {
        $percent = $progress->total === 0 ? 0 : (int) floor(100 * $progress->done / $progress->total);
        ?>
        <section class="fluko-admin__card" data-docimport-run="<?php echo esc_attr((string) $importId); ?>" data-action="<?php echo esc_attr($action); ?>"
            data-auto="<?php echo $error === '' ? '1' : '0'; ?>">
            <h2 class="fluko-admin__card-title"><?php echo esc_html($title); ?></h2>
            <p class="fluko-admin__hint"><?php echo esc_html($hint); ?></p>
            <div class="fluko-meter">
                <p class="fluko-meter__head">
                    <span class="fluko-meter__value" data-docimport-percent><?php echo esc_html($percent . '%'); ?></span>
                    <span class="fluko-meter__label" role="status" data-docimport-status
                        data-running="<?php esc_attr_e('Working...', 'fluko-document-import'); ?>"
                        data-paused="<?php esc_attr_e('Paused', 'fluko-document-import'); ?>"
                        data-waiting="<?php esc_attr_e('No connection to the site, trying again...', 'fluko-document-import'); ?>"></span>
                </p>
                <div class="fluko-meter__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr((string) $percent); ?>" aria-label="<?php esc_attr_e('Progress', 'fluko-document-import'); ?>">
                    <span class="fluko-meter__bar" style="--fluko-meter-value: <?php echo esc_attr((string) $percent); ?>%"></span>
                </div>
            </div>
            <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error <?php echo $error === '' ? 'hidden' : ''; ?>>
                <p><?php echo esc_html($error); ?></p>
            </div>
            <div class="fluko-admin__actions">
                <button type="button" class="fluko-btn fluko-btn--accent" data-docimport-continue <?php echo $error === '' ? 'hidden' : ''; ?>><?php esc_html_e('Continue', 'fluko-document-import'); ?></button>
                <?php $button(); ?>
            </div>
        </section>
        <?php
    }
}
