<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Kernel\Hooks;
use Fluko\DocImport\Kernel\Module;

defined('ABSPATH') || exit;

/** Forgets pages that are deleted for good, and a document without any page. */
final class DeletedPages implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly DocumentRepository $documents,
    ) {}

    public function register(): void
    {
        // Other plugins run this action too, the number may come as a string.
        $this->hooks->action('deleted_post', function (mixed $id, mixed $post): void {
            if (! is_numeric($id) || ! $post instanceof \WP_Post || ! is_post_type_hierarchical($post->post_type)) {
                return;
            }

            $id = (int) $id;
            $page = $this->documents->page($id);

            if ($page === null) {
                return;
            }

            $this->documents->deletePage($id);

            if ($this->documents->countPages($page->documentId) === 0) {
                $this->documents->forget($page->documentId);
            } elseif (! $page->isMissing) {
                $this->documents->skip($page->documentId, $page->title);
            }
        }, 10, 2);
    }
}
