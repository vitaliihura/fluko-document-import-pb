<?php

declare(strict_types=1);

namespace Fluko\DocImport\Kernel\Admin;

use Fluko\DocImport\Kernel\Health\ErrorDigest;
use Fluko\DocImport\Kernel\Log\DebugMode;
use Fluko\DocImport\Kernel\Log\LogDirectory;
use Fluko\DocImport\Kernel\Log\RecentErrors;
use Fluko\DocImport\Kernel\PluginInfo;
use Fluko\DocImport\Kernel\RunsInSafeMode;
use Fluko\DocImport\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Diagnostics tab of the settings screen: safe mode, debug logging, the error
 * digest, recent errors and the log itself.
 */
final class Diagnostics implements RunsInSafeMode
{
    private const SAVE = 'fluko_docimport_diagnostics';
    private const DOWNLOAD = 'fluko_docimport_log_download';
    private const TAIL = 500;

    /** Recent errors on one page, the list keeps RecentErrors::LIMIT. */
    private const ERRORS_PER_PAGE = 10;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly DebugMode $debugMode,
        private readonly SafeMode $safeMode,
        private readonly RecentErrors $recentErrors,
        private readonly ?LogDirectory $directory,
    ) {}

    public function register(): void
    {
        add_action('admin_post_' . self::SAVE, [$this, 'save']);
        add_action('admin_post_' . self::DOWNLOAD, [$this, 'download']);
    }

    public function save(): void
    {
        $this->authorize(self::SAVE);

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in authorize().
        if (isset($_POST['reset_safe_mode'])) {
            $this->safeMode->reset();
        } elseif (isset($_POST['clear_errors'])) {
            $this->recentErrors->clear();
        } else {
            // A screen may save debug logging and the digest separately.
            $section = isset($_POST['section']) ? sanitize_key(wp_unslash($_POST['section'])) : 'all';

            if ($section !== 'digest') {
                $debug = isset($_POST['debug']) ? (int) sanitize_text_field(wp_unslash($_POST['debug'])) : 0;

                // -1 keeps debug logging running until its current end.
                if ($debug === 0) {
                    $this->debugMode->disable();
                } elseif ($debug > 0) {
                    $this->debugMode->enable($debug);
                }
            }

            if ($section !== 'debug') {
                ErrorDigest::save(
                    isset($_POST['digest_enabled']),
                    isset($_POST['digest_email']) ? sanitize_email(wp_unslash($_POST['digest_email'])) : '',
                );
            }
        }
        // phpcs:enable

        wp_safe_redirect(add_query_arg('updated', '1', $this->info->settingsUrl('diagnostics')));
        exit;
    }

    public function download(): void
    {
        $this->authorize(self::DOWNLOAD);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in authorize().
        $date = isset($_GET['date']) ? sanitize_text_field(wp_unslash($_GET['date'])) : '';
        $files = $this->directory?->files()[$date] ?? [];

        if ($files === []) {
            wp_die(esc_html__('There is no log for this day.', 'fluko-document-import'), '', ['response' => 404]);
        }

        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header(sprintf('Content-Disposition: attachment; filename="%s-%s.log"', $this->info->slug, $date));

        foreach ($files as $file) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text download, not HTML.
            echo (string) file_get_contents($file);
        }

        exit;
    }

    public function render(): void
    {
        ?>
        <div class="fluko-admin__stack">
            <section class="fluko-admin__card">
                <h2 class="fluko-admin__card-title"><?php esc_html_e('Status', 'fluko-document-import'); ?></h2>
                <?php $this->renderStatus(); ?>
            </section>

            <form class="fluko-admin__card" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <h2 class="fluko-admin__card-title"><?php esc_html_e('Logging and alerts', 'fluko-document-import'); ?></h2>
                <p class="fluko-admin__hint"><?php esc_html_e('Errors and warnings are always logged. Debug logging also records successful steps and switches itself off.', 'fluko-document-import'); ?></p>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
                <?php wp_nonce_field(self::SAVE); ?>
                <?php $this->renderSettings(); ?>
                <div class="fluko-admin__actions">
                    <button type="submit" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Save', 'fluko-document-import'); ?></button>
                </div>
            </form>

            <section class="fluko-admin__card">
                <h2 class="fluko-admin__card-title"><?php esc_html_e('Recent errors', 'fluko-document-import'); ?></h2>
                <?php $this->renderRecentErrors(); ?>
            </section>

            <section class="fluko-admin__card">
                <h2 class="fluko-admin__card-title"><?php esc_html_e('Log', 'fluko-document-import'); ?></h2>
                <?php $this->renderLog(); ?>
            </section>
        </div>
        <?php
    }

    /**
     * Safe mode as a check list row, with the button that turns it off.
     */
    public function renderSafeModeRow(): void
    {
        $state = $this->safeMode->state();

        if ($this->safeMode->byConstant()) {
            echo '<li data-state="warning"><strong>' . esc_html__('Safe mode is on', 'fluko-document-import') . '</strong><span class="fluko-checks__detail">' . esc_html__('Set in wp-config.php. Import is off until the constant is removed.', 'fluko-document-import') . '</span></li>';

            return;
        }

        if ($state === null) {
            echo '<li><strong>' . esc_html__('Safe mode is off', 'fluko-document-import') . '</strong><span class="fluko-checks__detail">' . esc_html__('No repeated errors, every feature runs.', 'fluko-document-import') . '</span></li>';

            return;
        }
        ?>
        <li data-state="error">
            <strong><?php esc_html_e('Safe mode is on', 'fluko-document-import'); ?></strong>
            <span class="fluko-checks__detail">
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: date and time, 2: where the errors happened */
                    __('Since %1$s after repeated errors in %2$s. Import is off.', 'fluko-document-import'),
                    wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $state['since']),
                    $state['reason'],
                ));
        ?>
            </span>
            <form class="fluko-checks__action" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
                <?php wp_nonce_field(self::SAVE); ?>
                <button type="submit" name="reset_safe_mode" value="1" class="fluko-btn fluko-btn--ink fluko-btn--sm"><?php esc_html_e('Turn it off', 'fluko-document-import'); ?></button>
            </form>
        </li>
        <?php
    }

    public function renderDebugCard(): void
    {
        ?>
        <form class="fluko-admin__card" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Debug logging', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Errors and warnings are always logged. Debug logging also records successful steps and switches itself off. Keys and card data are never written.', 'fluko-document-import'); ?></p>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
            <input type="hidden" name="section" value="debug">
            <?php wp_nonce_field(self::SAVE); ?>
            <div class="fluko-admin__fields">
                <?php $this->renderDebugField(); ?>
            </div>
            <?php if (! $this->debugMode->byConstant()) : ?>
                <button type="submit" class="fluko-btn fluko-btn--ink fluko-btn--sm"><?php esc_html_e('Apply', 'fluko-document-import'); ?></button>
            <?php endif; ?>
        </form>
        <?php
    }

    public function renderDigestCard(): void
    {
        $digest = ErrorDigest::settings();
        ?>
        <form class="fluko-admin__card" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Error digest', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('One email a day when critical errors happen, nothing on quiet days.', 'fluko-document-import'); ?></p>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
            <input type="hidden" name="section" value="digest">
            <?php wp_nonce_field(self::SAVE); ?>
            <div class="fluko-admin__fields">
                <label class="fluko-switch">
                    <input type="checkbox" name="digest_enabled" value="1" <?php checked($digest['enabled']); ?>>
                    <span class="fluko-switch__text"><strong><?php esc_html_e('Send the digest', 'fluko-document-import'); ?></strong></span>
                </label>
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-docimport-digest-email"><?php esc_html_e('Email', 'fluko-document-import'); ?></label>
                    <input type="email" class="fluko-field" id="fluko-docimport-digest-email" name="digest_email"
                        value="<?php echo esc_attr($digest['email']); ?>"
                        placeholder="<?php echo esc_attr((string) get_option('admin_email')); ?>">
                </div>
            </div>
            <button type="submit" class="fluko-btn fluko-btn--ink fluko-btn--sm"><?php esc_html_e('Save', 'fluko-document-import'); ?></button>
        </form>
        <?php
    }

    public function renderRecentErrorsCard(): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Recent errors', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Errors and warnings of the plugin itself, the latest first.', 'fluko-document-import'); ?>
                <?php
                /* translators: %d: number of entries the list keeps. */
                echo esc_html(sprintf(__('The list keeps the last %d, a repeat raises the count of its entry.', 'fluko-document-import'), RecentErrors::LIMIT));
        ?>
            </p>
            <?php $this->renderRecentErrors(); ?>
        </section>
        <?php
    }

    private function renderStatus(): void
    {
        $state = $this->safeMode->state();

        if ($this->safeMode->byConstant()) {
            echo '<p class="fluko-status fluko-status--warning">' . esc_html__('Safe mode is on, set in wp-config.php.', 'fluko-document-import') . '</p>';

            return;
        }

        if ($state === null) {
            echo '<p class="fluko-status fluko-status--ok">' . esc_html__('The plugin runs normally.', 'fluko-document-import') . '</p>';

            return;
        }

        printf(
            '<p class="fluko-admin__message fluko-admin__message--warning">%s</p>',
            esc_html(sprintf(
                /* translators: 1: date and time, 2: where the errors happened */
                __('Safe mode is on since %1$s after repeated errors in %2$s. Import is off.', 'fluko-document-import'),
                wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $state['since']),
                $state['reason'],
            )),
        );
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
            <?php wp_nonce_field(self::SAVE); ?>
            <button type="submit" name="reset_safe_mode" value="1" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Turn safe mode off', 'fluko-document-import'); ?></button>
        </form>
        <?php
    }

    private function renderSettings(): void
    {
        $digest = ErrorDigest::settings();
        ?>
        <div class="fluko-admin__fields">
            <?php $this->renderDebugField(); ?>
            <label class="fluko-check">
                <input type="checkbox" class="fluko-check__input" name="digest_enabled" value="1" <?php checked($digest['enabled']); ?>>
                <span><?php esc_html_e('Send one email a day when critical errors happen', 'fluko-document-import'); ?></span>
            </label>
            <div class="fluko-admin__field">
                <label class="fluko-label" for="fluko-docimport-digest-email"><?php esc_html_e('Send to', 'fluko-document-import'); ?></label>
                <input type="email" class="fluko-field" id="fluko-docimport-digest-email" name="digest_email"
                    value="<?php echo esc_attr($digest['email']); ?>"
                    placeholder="<?php echo esc_attr((string) get_option('admin_email')); ?>">
            </div>
        </div>
        <?php
    }

    private function renderDebugField(): void
    {
        $until = $this->debugMode->until();
        $options = [];

        if ($until !== null) {
            $options[-1] = sprintf(
                /* translators: %s: date and time */
                __('On until %s', 'fluko-document-import'),
                wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $until),
            );
        }

        $options += [
            0 => __('Off', 'fluko-document-import'),
            HOUR_IN_SECONDS => __('On for 1 hour', 'fluko-document-import'),
            DAY_IN_SECONDS => __('On for 24 hours', 'fluko-document-import'),
            WEEK_IN_SECONDS => __('On for 7 days', 'fluko-document-import'),
        ];
        ?>
            <div class="fluko-admin__field">
                <label class="fluko-label" for="fluko-docimport-debug"><?php esc_html_e('Debug logging', 'fluko-document-import'); ?></label>
                <?php if ($this->debugMode->byConstant()) : ?>
                    <p class="fluko-status fluko-status--warning"><?php esc_html_e('On, set in wp-config.php', 'fluko-document-import'); ?></p>
                <?php else : ?>
                    <select class="fluko-field" id="fluko-docimport-debug" name="debug">
                        <?php foreach ($options as $seconds => $label) : ?>
                            <option value="<?php echo esc_attr((string) $seconds); ?>" <?php selected($seconds === ($until === null ? 0 : -1)); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
        <?php
    }

    /**
     * @param string $tab Tab the page links return to.
     */
    private function renderRecentErrors(string $tab = 'diagnostics'): void
    {
        $entries = $this->recentErrors->all();

        if ($entries === []) {
            echo '<p class="fluko-admin__empty">' . esc_html__('No errors or warnings so far.', 'fluko-document-import') . '</p>';

            return;
        }

        $total = count($entries);
        $pages = (int) ceil($total / self::ERRORS_PER_PAGE);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the page.
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $page = min($page, $pages);
        $first = ($page - 1) * self::ERRORS_PER_PAGE;
        $shown = array_slice($entries, $first, self::ERRORS_PER_PAGE);
        $url = fn(int $to): string => $to > 1 ? add_query_arg('paged', $to, $this->info->settingsUrl($tab)) : $this->info->settingsUrl($tab);
        ?>
        <table class="fluko-table">
            <thead>
                <tr>
                    <th><?php esc_html_e('Time', 'fluko-document-import'); ?></th>
                    <th><?php esc_html_e('Level', 'fluko-document-import'); ?></th>
                    <th><?php esc_html_e('Message', 'fluko-document-import'); ?></th>
                    <th><?php esc_html_e('Times', 'fluko-document-import'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shown as $entry) : ?>
                    <tr>
                        <td data-label="<?php esc_attr_e('Time', 'fluko-document-import'); ?>"><?php echo esc_html((string) wp_date('Y-m-d H:i:s', $entry['time'])); ?></td>
                        <td data-label="<?php esc_attr_e('Level', 'fluko-document-import'); ?>"><?php echo esc_html(strtoupper($entry['level'])); ?></td>
                        <td data-label="<?php esc_attr_e('Message', 'fluko-document-import'); ?>"><span><?php echo esc_html($entry['message']); ?> <code><?php echo esc_html($entry['request']); ?></code></span></td>
                        <td data-label="<?php esc_attr_e('Times', 'fluko-document-import'); ?>"><?php echo esc_html((string) $entry['count']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <nav class="fluko-pager" aria-label="<?php esc_attr_e('Pages of recent errors', 'fluko-document-import'); ?>">
            <span>
                <?php
                /* translators: 1: first entry on the page, 2: last entry on the page, 3: number of entries. */
                echo esc_html(sprintf(__('Entries %1$d to %2$d of %3$d', 'fluko-document-import'), $first + 1, $first + count($shown), $total));
        ?>
            </span>
            <?php if ($pages > 1) : ?>
                <span class="fluko-pager__links">
                    <?php if ($page > 1) : ?>
                        <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page - 1)); ?>" rel="prev"><?php esc_html_e('Newer', 'fluko-document-import'); ?></a>
                    <?php endif; ?>
                    <?php if ($page < $pages) : ?>
                        <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page + 1)); ?>" rel="next"><?php esc_html_e('Older', 'fluko-document-import'); ?></a>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
        </nav>
        <form class="fluko-admin__actions" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
            <?php wp_nonce_field(self::SAVE); ?>
            <button type="submit" name="clear_errors" value="1" class="fluko-btn fluko-btn--line"><?php esc_html_e('Clear the list', 'fluko-document-import'); ?></button>
        </form>
        <?php
    }

    /**
     * @param string $tab Tab the day filter returns to.
     */
    public function renderLog(string $tab = 'diagnostics'): void
    {
        if ($this->directory === null) {
            $url = class_exists(\Automattic\WooCommerce\Utilities\LoggingUtil::class)
                ? \Automattic\WooCommerce\Utilities\LoggingUtil::get_logs_tab_url()
                : admin_url('admin.php?page=wc-status&tab=logs');

            printf(
                '<p>%s <a href="%s">%s</a></p>',
                esc_html__('The log is kept by WooCommerce.', 'fluko-document-import'),
                esc_url(add_query_arg('source', $this->info->slug, $url)),
                esc_html__('Open WooCommerce logs', 'fluko-document-import'),
            );

            return;
        }

        $days = $this->directory->files();

        if ($days === []) {
            echo '<p class="fluko-admin__empty">' . esc_html__('The log is empty.', 'fluko-document-import') . '</p>';

            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only filter.
        $date = isset($_GET['date']) ? sanitize_text_field(wp_unslash($_GET['date'])) : '';
        $date = isset($days[$date]) ? $date : (string) array_key_first($days);
        ?>
        <form class="fluko-admin__actions" method="get" action="<?php echo esc_url((string) strtok($this->info->settingsUrl(), '?')); ?>">
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- echoes the current page back.?>
            <input type="hidden" name="page" value="<?php echo esc_attr(isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''); ?>">
            <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
            <label class="fluko-label" for="fluko-docimport-log-date"><?php esc_html_e('Day', 'fluko-document-import'); ?></label>
            <select class="fluko-field" id="fluko-docimport-log-date" name="date">
                <?php foreach (array_keys($days) as $day) : ?>
                    <option value="<?php echo esc_attr($day); ?>" <?php selected($day, $date); ?>><?php echo esc_html($day); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="fluko-btn fluko-btn--line"><?php esc_html_e('Show', 'fluko-document-import'); ?></button>
            <a class="fluko-btn fluko-btn--ink" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::DOWNLOAD . '&date=' . $date), self::DOWNLOAD)); ?>"><?php esc_html_e('Download', 'fluko-document-import'); ?></a>
        </form>
        <pre class="fluko-admin__log"><?php echo esc_html(implode("\n", $this->tail($days[$date]))); ?></pre>
        <?php
    }

    /**
     * Last lines of one day without loading every part into memory at once.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function tail(array $files): array
    {
        $lines = [];

        foreach ($files as $file) {
            $reader = new \SplFileObject($file, 'r');

            while (! $reader->eof()) {
                $line = rtrim((string) $reader->fgets(), "\r\n");

                if ($line === '') {
                    continue;
                }

                $lines[] = $line;

                if (count($lines) >= self::TAIL * 2) {
                    $lines = array_slice($lines, -self::TAIL);
                }
            }
        }

        return array_slice($lines, -self::TAIL);
    }

    private function authorize(string $action): void
    {
        check_admin_referer($action);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to do this.', 'fluko-document-import'), '', ['response' => 403]);
        }
    }
}
