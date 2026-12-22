<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

defined('ABSPATH') || exit;

final class StorageError extends \RuntimeException
{
    /**
     * @throws self
     */
    public static function raise(string $action): never
    {
        global $wpdb;

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log, never to a page.
        throw new self($action . ' failed: ' . $wpdb->last_error);
    }
}
