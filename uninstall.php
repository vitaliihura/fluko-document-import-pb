<?php

/**
 * Removes plugin data when the plugin is deleted, but only if the owner asked
 * for it in the settings. Deleting a plugin to reinstall it must not wipe
 * its configuration.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

(static function (): void {
    $options = [
        'fluko_docimport_options',
        'fluko_docimport_schema_version',
        'fluko_docimport_safe_mode',
        'fluko_docimport_debug_until',
        'fluko_docimport_recent_errors',
        'fluko_docimport_digest',
        'fluko_docimport_digest_sent',
        'fluko_docimport_boot_failure',
    ];

    $cleanSite = static function () use ($options): void {
        $settings = get_option('fluko_docimport_options', []);

        if (! is_array($settings) || empty($settings['delete_data'])) {
            return;
        }

        foreach ($options as $option) {
            delete_option($option);
        }

        global $wpdb;

        // The pages stay: they belong to the site, only the records about them go.
        foreach (['documents', 'pages', 'imports', 'items'] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables of the plugin.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'fluko_docimport_' . $table));
        }

        delete_metadata('post', 0, '_fluko_docimport_hash', '', true);
        delete_transient('fluko_docimport_failures');
        delete_transient('fluko_docimport_migration_failed');
        wp_clear_scheduled_hook('fluko_docimport_daily');
        wp_unschedule_hook('fluko_docimport_watch');

        // The plugin is not loaded here, so a moved log directory set through
        // the fluko_docimport_log_directory filter is not seen.
        $uploads = wp_upload_dir(null, false);
        $directory = $uploads['basedir'] . '/fluko-logs';
        $found = glob($directory . '/*.log');

        foreach ($found === false ? [] : $found as $file) {
            if (preg_match('/^fluko-document-import(?:\.\d+)?-\d{4}-\d{2}-\d{2}-[a-f0-9]{16}\.log$/', basename($file)) === 1) {
                wp_delete_file($file);
            }
        }

        $documents = glob($uploads['basedir'] . '/fluko-document-import/fluko-document-import-*');

        foreach ($documents === false ? [] : $documents as $file) {
            wp_delete_file($file);
        }

        // The directory itself stays: other Fluko plugins may log there, and
        // removing it needs rmdir, which the catalogue checks reject.
    };

    if (! is_multisite()) {
        $cleanSite();
    } else {
        // Options and uploads are per site, so each site is cleaned separately.
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            $cleanSite();
            restore_current_blog();
        }
    }

    delete_metadata('user', 0, 'fluko_docimport_errors_dismissed', '', true);
})();
