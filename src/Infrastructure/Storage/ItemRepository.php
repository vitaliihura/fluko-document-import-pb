<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

use Fluko\DocImport\Domain\Import\ItemKind;
use Fluko\DocImport\Domain\Import\ItemState;

defined('ABSPATH') || exit;

// Rows change between two requests of one import, so a cached read would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

final class ItemRepository
{
    /**
     * @param array<string, mixed> $data
     * @param int                  $objectId An existing page that the section updates.
     */
    public function add(int $importId, ItemKind $kind, int $position, array $data, int $objectId = 0): void
    {
        global $wpdb;

        $added = $wpdb->insert(Tables::items(), [
            'import_id' => $importId,
            'kind' => $kind->value,
            'position' => $position,
            'state' => ItemState::Waiting->value,
            'object_id' => $objectId,
            'data' => Tables::encode($data),
            'backup' => '',
        ]);

        if ($added === false) {
            StorageError::raise('Adding an item');
        }
    }

    /**
     * The order of work: all pages get an address, then pictures are saved,
     * then the text is written, since it needs both. Nobody sees a new page
     * until all texts are ready.
     */
    public function next(int $importId): ?ItemRecord
    {
        return $this->first($importId, ItemKind::Page, false, ItemState::Waiting)
            ?? $this->first($importId, ItemKind::Image, false, ItemState::Waiting, ItemState::Created)
            ?? $this->first($importId, ItemKind::Page, false, ItemState::Created)
            ?? $this->first($importId, ItemKind::Page, false, ItemState::Written);
    }

    /** From the last page to the first, so a page goes after the pages under it. */
    public function nextToUndo(int $importId): ?ItemRecord
    {
        return $this->first($importId, ItemKind::Page, true, ItemState::Waiting, ItemState::Created, ItemState::Written, ItemState::Done);
    }

    /** Counted before the work: a try that kills the request counts too. */
    public function countAttempt(ItemRecord $item): int
    {
        global $wpdb;

        if ($wpdb->query($wpdb->prepare('UPDATE %i SET attempts = attempts + 1 WHERE id = %d', Tables::items(), $item->id)) === false) {
            StorageError::raise('Counting an attempt');
        }

        return $item->attempts + 1;
    }

    public function resetAttempts(int $importId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('UPDATE %i SET attempts = 0 WHERE import_id = %d', Tables::items(), $importId));
    }

    /**
     * @param array<string, mixed> $backup Kept when empty.
     */
    public function move(ItemRecord $item, ItemState $state, int $objectId, array $backup = []): void
    {
        global $wpdb;

        $values = ['state' => $state->value, 'object_id' => $objectId, 'attempts' => 0];

        if ($backup !== []) {
            $values['backup'] = Tables::encode($backup);
        }

        if ($wpdb->update(Tables::items(), $values, ['id' => $item->id]) === false) {
            StorageError::raise('Updating an item');
        }
    }

    /**
     * Pages or attachments by position.
     *
     * @return array<int, int>
     */
    public function objects(int $importId, ItemKind $kind): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT position, object_id FROM %i WHERE import_id = %d AND kind = %s AND object_id > 0 AND state <> %s ORDER BY position',
            Tables::items(),
            $importId,
            $kind->value,
            ItemState::Skipped->value,
        ), ARRAY_A);

        return array_map(intval(...), array_column(is_array($rows) ? $rows : [], 'object_id', 'position'));
    }

    /**
     * Pictures by the key used in the text.
     *
     * @return array<string, int>
     */
    public function images(int $importId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT data, object_id FROM %i WHERE import_id = %d AND kind = %s AND state = %s',
            Tables::items(),
            $importId,
            ItemKind::Image->value,
            ItemState::Done->value,
        ), ARRAY_A);
        $images = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $images[(string) (Tables::decode((string) $row['data'])['key'] ?? '')] = (int) $row['object_id'];
        }

        return $images;
    }

    /**
     * @return array<string, array<string, int>> Number of items by kind and state.
     */
    public function count(int $importId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT kind, state, COUNT(*) AS items FROM %i WHERE import_id = %d GROUP BY kind, state', Tables::items(), $importId), ARRAY_A);
        $count = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $count[(string) $row['kind']][(string) $row['state']] = (int) $row['items'];
        }

        return $count;
    }

    /**
     * @return list<ItemRecord>
     */
    public function pages(int $importId, int $afterPosition, int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE import_id = %d AND kind = %s AND position > %d ORDER BY position LIMIT %d',
            Tables::items(),
            $importId,
            ItemKind::Page->value,
            $afterPosition,
            $limit,
        ), ARRAY_A);

        return array_map(self::record(...), is_array($rows) ? array_values($rows) : []);
    }

    /** The text of a finished import is on the pages, a second copy is not needed. */
    public function dropData(int $importId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("UPDATE %i SET data = '' WHERE import_id = %d", Tables::items(), $importId));
    }

    /** Only the last import of a document can be undone, older copies are not needed. */
    public function dropBackups(int $documentId, int $exceptImportId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            // SQLite cannot delete with a join.
            'DELETE FROM %i WHERE import_id IN (SELECT id FROM %i WHERE document_id = %d AND id <> %d)',
            Tables::items(),
            Tables::imports(),
            $documentId,
            $exceptImportId,
        ));
    }

    private function first(int $importId, ItemKind $kind, bool $isLast, ItemState ...$states): ?ItemRecord
    {
        global $wpdb;

        $marks = implode(', ', array_fill(0, count($states), '%s'));
        $values = [Tables::items(), $importId, $kind->value, ...array_map(static fn(ItemState $state): string => $state->value, $states)];
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one placeholder for every state.
        $row = $isLast
            ? $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE import_id = %d AND kind = %s AND state IN ($marks) ORDER BY position DESC LIMIT 1", $values), ARRAY_A)
            : $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE import_id = %d AND kind = %s AND state IN ($marks) ORDER BY position ASC LIMIT 1", $values), ARRAY_A);
        // phpcs:enable

        return is_array($row) ? self::record($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row): ItemRecord
    {
        return new ItemRecord(
            (int) $row['id'],
            ItemKind::from((string) $row['kind']),
            (int) $row['position'],
            ItemState::from((string) $row['state']),
            (int) $row['object_id'],
            (int) $row['attempts'],
            Tables::decode((string) $row['data']),
            Tables::decode((string) $row['backup']),
        );
    }
}
