<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

defined('ABSPATH') || exit;

final class Tables
{
    public static function documents(): string
    {
        return self::name('documents');
    }

    public static function pages(): string
    {
        return self::name('pages');
    }

    public static function imports(): string
    {
        return self::name('imports');
    }

    public static function items(): string
    {
        return self::name('items');
    }

    /**
     * @throws StorageError
     */
    public static function create(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $documents = self::documents();
        $pages = self::pages();
        $imports = self::imports();
        $items = self::items();

        // dbDelta needs this exact formatting.
        dbDelta("CREATE TABLE $documents (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title text NOT NULL,
            root_id bigint(20) unsigned NOT NULL DEFAULT 0,
            settings longtext NOT NULL,
            link text,
            check_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY check_at (check_at)
        ) $charset;");

        dbDelta("CREATE TABLE $pages (
            page_id bigint(20) unsigned NOT NULL,
            document_id bigint(20) unsigned NOT NULL,
            position int(10) unsigned NOT NULL DEFAULT 0,
            title text NOT NULL,
            content longtext NOT NULL,
            source_hash char(32) NOT NULL DEFAULT '',
            saved_hash char(32) NOT NULL DEFAULT '',
            is_missing tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (page_id),
            KEY document_id (document_id,position)
        ) $charset;");

        dbDelta("CREATE TABLE $imports (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            document_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            state varchar(20) NOT NULL,
            file_name text NOT NULL,
            work_file varchar(100) NOT NULL DEFAULT '',
            details longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY document_id (document_id),
            KEY state (state)
        ) $charset;");

        dbDelta("CREATE TABLE $items (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            import_id bigint(20) unsigned NOT NULL,
            kind varchar(10) NOT NULL,
            position int(10) unsigned NOT NULL,
            state varchar(10) NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
            data longtext NOT NULL,
            backup longtext NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY item (import_id,kind,position)
        ) $charset;");

        foreach ([$documents, $pages, $imports, $items] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- structure, not data.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                StorageError::raise('Creating the table ' . $table);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encode(array $data): string
    {
        global $wpdb;

        // Old three byte tables refuse rare letters, escaped they are plain ASCII.
        $json = wp_json_encode($data, $wpdb->charset === 'utf8mb4' ? JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES : 0);

        return $json === false ? throw new \RuntimeException('Data could not be encoded: ' . esc_html(json_last_error_msg())) : $json;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $json): array
    {
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function name(string $table): string
    {
        global $wpdb;

        return $wpdb->prefix . 'fluko_docimport_' . $table;
    }
}
