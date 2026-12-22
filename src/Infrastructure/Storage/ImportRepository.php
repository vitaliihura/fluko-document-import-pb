<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

use Fluko\DocImport\Domain\Import\ImportState;

defined('ABSPATH') || exit;

// Rows change between two requests of one import, so a cached read would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

final class ImportRepository
{
    /**
     * @param array<string, mixed> $details
     */
    public function add(int $documentId, int $userId, string $fileName, string $workFile, array $details): int
    {
        global $wpdb;

        $added = $wpdb->insert(Tables::imports(), [
            'document_id' => $documentId,
            'user_id' => $userId,
            'state' => ImportState::Reading->value,
            'file_name' => $fileName,
            'work_file' => $workFile,
            'details' => Tables::encode($details),
            'created_at' => Tables::now(),
            'updated_at' => Tables::now(),
        ]);

        return $added === false ? StorageError::raise('Adding an import') : (int) $wpdb->insert_id;
    }

    public function find(int $id): ?ImportRecord
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Tables::imports(), $id), ARRAY_A);

        return is_array($row) ? self::record($row) : null;
    }

    /**
     * Only one request can take an import out of the preview.
     *
     * @param array<string, mixed> $details
     */
    public function begin(int $id, array $details): bool
    {
        global $wpdb;

        $changed = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET state = %s, details = %s, updated_at = %s WHERE id = %d AND state = %s',
            Tables::imports(),
            ImportState::Running->value,
            Tables::encode($details),
            Tables::now(),
            $id,
            ImportState::Preview->value,
        ));

        return $changed === false ? StorageError::raise('Starting an import') : $changed === 1;
    }

    public function setDocument(int $id, int $documentId): void
    {
        global $wpdb;

        if ($wpdb->update(Tables::imports(), ['document_id' => $documentId], ['id' => $id]) === false) {
            StorageError::raise('Updating an import');
        }
    }

    public function delete(int $id): void
    {
        global $wpdb;

        $wpdb->delete(Tables::imports(), ['id' => $id]);
    }

    /**
     * Files uploaded but not imported yet.
     *
     * @return list<ImportRecord>
     */
    public function previews(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE state IN (%s, %s) ORDER BY id DESC', Tables::imports(), ImportState::Reading->value, ImportState::Preview->value), ARRAY_A);

        return array_map(self::record(...), is_array($rows) ? array_values($rows) : []);
    }

    /** The latest import of a document that has begun and is not undone. */
    public function latest(int $documentId): ?ImportRecord
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE document_id = %d AND state NOT IN (%s, %s, %s) ORDER BY id DESC LIMIT 1',
            Tables::imports(),
            $documentId,
            ImportState::Undone->value,
            ImportState::Reading->value,
            ImportState::Preview->value,
        ), ARRAY_A);

        return is_array($row) ? self::record($row) : null;
    }

    /** True when no import of the document is running, stopped or half undone. */
    public function areFinished(int $documentId, int $exceptId = 0): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE document_id = %d AND id <> %d AND state NOT IN (%s, %s, %s, %s)',
            Tables::imports(),
            $documentId,
            $exceptId,
            ImportState::Undone->value,
            ImportState::Reading->value,
            ImportState::Preview->value,
            ImportState::Done->value,
        )) === 0;
    }

    public function setState(int $id, ImportState $state): void
    {
        $this->update($id, ['state' => $state->value]);
    }

    public function forgetFile(int $id): void
    {
        $this->update($id, ['work_file' => '']);
    }

    /**
     * Imports nobody has touched for a while that still keep a file.
     *
     * @return list<ImportRecord>
     */
    public function abandoned(int $seconds): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE work_file <> '' AND updated_at < %s",
            Tables::imports(),
            gmdate('Y-m-d H:i:s', time() - $seconds),
        ), ARRAY_A);

        return array_map(self::record(...), is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @param array<string, string> $values
     */
    private function update(int $id, array $values): void
    {
        global $wpdb;

        if ($wpdb->update(Tables::imports(), $values + ['updated_at' => Tables::now()], ['id' => $id]) === false) {
            StorageError::raise('Updating an import');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row): ImportRecord
    {
        return new ImportRecord(
            (int) $row['id'],
            (int) $row['document_id'],
            (int) $row['user_id'],
            ImportState::tryFrom((string) $row['state']) ?? ImportState::Failed,
            (string) $row['file_name'],
            (string) $row['work_file'],
            Tables::decode((string) $row['details']),
            (int) strtotime($row['updated_at'] . ' UTC'),
        );
    }
}
