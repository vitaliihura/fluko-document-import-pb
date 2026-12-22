<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

use Fluko\DocImport\Domain\Import\ImportState;

defined('ABSPATH') || exit;

final class ImportRecord
{
    /**
     * @param string               $workFile Name of the uploaded file inside the work folder, empty once it is deleted.
     * @param array<string, mixed> $details
     * @param int                  $updatedAt Unix time.
     */
    public function __construct(
        public readonly int $id,
        public readonly int $documentId,
        public readonly int $userId,
        public readonly ImportState $state,
        public readonly string $fileName,
        public readonly string $workFile,
        public readonly array $details,
        public readonly int $updatedAt,
    ) {}
}
