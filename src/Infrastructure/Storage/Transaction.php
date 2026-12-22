<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

defined('ABSPATH') || exit;

// Rows change between two requests of one import, so a cached read would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * A page and the record about it are written together. If the request dies
 * between them, the database drops both and the next step starts clean.
 */
final class Transaction
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(callable $work): mixed
    {
        global $wpdb;

        $wpdb->query('START TRANSACTION');

        try {
            $result = $work();
            $wpdb->query('COMMIT');
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');

            throw $error;
        }

        return $result;
    }
}
