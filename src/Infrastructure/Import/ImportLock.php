<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/**
 * One request at a time works on an import: a second tab or a retry after a
 * timeout must not write the same pages. Both kinds of the lock are freed by
 * themselves when the request that holds them dies.
 */
final class ImportLock
{
    public function __construct(private readonly WorkFolder $folder) {}

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param callable(): T $busy
     *
     * @return T
     */
    public function hold(int $importId, callable $work, callable $busy): mixed
    {
        global $wpdb;

        // Lock names belong to the whole database server.
        $name = 'fluko_docimport_' . md5($wpdb->dbname . $wpdb->prefix . $importId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
        $answer = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));

        // An empty answer is an error of the database. Another request may hold
        // the named lock at that moment, so a file would not protect the pages.
        if ($answer === '0' || $answer === '') {
            return $busy();
        }

        // A database without named locks answers something else, SQLite says
        // '1=1'. Such a site runs on one server, so a locked file does the same.
        if ($answer !== '1') {
            return $this->holdFile($importId, $work, $busy);
        }

        try {
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param callable(): T $busy
     *
     * @return T
     */
    private function holdFile(int $importId, callable $work, callable $busy): mixed
    {
        $file = $this->folder->lock($importId);

        if ($file === null) {
            return $busy();
        }

        try {
            return $work();
        } finally {
            // Closing frees the lock.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem has no locks.
            fclose($file);
        }
    }
}
