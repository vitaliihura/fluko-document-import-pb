<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\PageImage;
use Fluko\DocImport\Domain\Docx\Package;

defined('ABSPATH') || exit;

/** Saves pictures of a document to the media library, each one once. */
final class ImageLibrary
{
    public const HASH = '_fluko_docimport_hash';

    /**
     * The file and its record only. Smaller sizes are made in a separate
     * step: they need most of the time and memory.
     *
     * @return int|null Null when WordPress does not accept the file.
     */
    public function add(Package $package, PageImage $image, string $title, int $parent, int $author): ?int
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $source = $package->stream($image->part);
        $temporary = wp_tempnam($image->key);

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a stream copy, the picture may be larger than the memory.
        $target = $source === null ? false : fopen($temporary, 'wb');

        try {
            if ($source === null || $target === false || stream_copy_to_stream($source, $target) === false) {
                return null;
            }

            fclose($target);
            // phpcs:enable
            $hash = (string) sha1_file($temporary);
            $existing = $this->find($hash);

            if ($existing !== null) {
                return $existing;
            }

            // WordPress looks only at the first bytes, a damaged file would show as a broken picture.
            if (wp_getimagesize($temporary) === false) {
                return null;
            }

            $name = sanitize_title(mb_substr($title, 0, 60));
            $upload = [
                'name' => sanitize_file_name(($name === '' ? 'document' : urldecode($name)) . '-' . substr($hash, 0, 8) . '.' . $image->type),
                'tmp_name' => $temporary,
            ];
            $file = wp_handle_sideload($upload, ['test_form' => false]);

            if (! isset($file['file'], $file['type'])) {
                return null;
            }

            $id = wp_insert_attachment(wp_slash([
                'post_title' => $image->alt !== '' ? $image->alt : $title,
                'post_mime_type' => $file['type'],
                'post_author' => $author,
            ]), $file['file'], $parent, true);

            if (is_wp_error($id)) {
                wp_delete_file($file['file']);

                return null;
            }

            update_post_meta($id, self::HASH, $hash);

            if ($image->alt !== '') {
                update_post_meta($id, '_wp_attachment_image_alt', wp_slash($image->alt));
            }

            return $id;
        } finally {
            if (is_file($temporary)) {
                wp_delete_file($temporary);
            }
        }
    }

    /** Goes on from the last finished size when a request was cut off. */
    public function makeSizes(int $id): void
    {
        require_once ABSPATH . 'wp-admin/includes/image.php';

        if (is_array(wp_get_attachment_metadata($id))) {
            wp_update_image_subsizes($id);
        } else {
            wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, (string) get_attached_file($id)));
        }
    }

    /**
     * @return array{id: int, url: string}|null
     */
    public function image(int $id): ?array
    {
        $source = wp_get_attachment_image_src($id, 'large');
        $url = $source === false ? wp_get_attachment_url($id) : $source[0];

        return is_string($url) && $url !== '' ? ['id' => $id, 'url' => $url] : null;
    }

    private function find(string $hash): ?int
    {
        $found = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'numberposts' => 1,
            'fields' => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- once per picture, the key is rare.
            'meta_key' => self::HASH,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
            'meta_value' => $hash,
        ]);
        $id = $found[0] ?? null;

        return is_int($id) && is_file((string) get_attached_file($id)) ? $id : null;
    }
}
