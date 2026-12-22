<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/**
 * One request at a time works on an import: a second tab or a retry after a
 * timeout must not write the same pages. The database frees the lock itself
 * when the request that holds it dies.
 */
final class ImportLock
{
    /**
     * @template T
     *
     * @param callable(): T $work
     * @param callable(): T $busy
     *
     * @return T
     */
    public static function hold(int $importId, callable $work, callable $busy): mixed
    {
        global $wpdb;

        // Lock names belong to the whole database server.
        $name = 'fluko_docimport_' . md5($wpdb->dbname . $wpdb->prefix . $importId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
        $isFree = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) === '1';

        if (! $isFree) {
            return $busy();
        }

        try {
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }
}
