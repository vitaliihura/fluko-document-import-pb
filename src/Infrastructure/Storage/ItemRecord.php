<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

use Fluko\DocImport\Domain\Import\ItemKind;
use Fluko\DocImport\Domain\Import\ItemState;

defined('ABSPATH') || exit;

/** One page or one picture of an import. */
final class ItemRecord
{
    /**
     * @param int                  $objectId Page or attachment, 0 until it exists.
     * @param int                  $attempts Tries of the current state, the running one included.
     * @param array<string, mixed> $data
     * @param array<string, mixed> $backup   The page before the import, empty for a new one.
     */
    public function __construct(
        public readonly int $id,
        public readonly ItemKind $kind,
        public readonly int $position,
        public readonly ItemState $state,
        public readonly int $objectId,
        public readonly int $attempts,
        public readonly array $data,
        public readonly array $backup,
    ) {}
}
