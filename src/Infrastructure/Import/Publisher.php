<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;

defined('ABSPATH') || exit;

/**
 * Publishes drafts and pages waiting for review, parents before the pages
 * under them. A private page was hidden on purpose and stays private.
 */
final class Publisher
{
    private const CHUNK = 20;

    public function __construct(private readonly DocumentRepository $documents) {}

    /**
     * @param array<string, int> $statuses Number of pages by status.
     */
    public static function waiting(array $statuses): int
    {
        return ($statuses['draft'] ?? 0) + ($statuses['pending'] ?? 0);
    }

    /**
     * @param int $after Position the previous step stopped at, -1 to begin.
     *
     * @return int|null Position for the next step, null when all pages are done.
     */
    public function step(int $documentId, int $after, ?Budget $budget = null): ?int
    {
        $budget ??= new Budget();

        while (($drafts = $this->documents->drafts($documentId, $after, self::CHUNK)) !== []) {
            foreach ($drafts as $after => $id) {
                // Another plugin may refuse to publish, so the step goes on by position.
                wp_update_post(['ID' => $id, 'post_status' => 'publish']);

                if ($budget->isSpent()) {
                    return $after;
                }
            }
        }

        return null;
    }
}
