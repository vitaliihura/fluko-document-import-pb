<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Storage;

use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Link\CheckPeriod;
use Fluko\DocImport\Domain\Link\DocumentLink;
use Fluko\DocImport\Domain\Update\PageRecord;

defined('ABSPATH') || exit;

// Rows change between two requests of one import, so a cached read would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Documents and the pages that belong to them. */
final class DocumentRepository
{
    /**
     * @param array<string, mixed> $settings
     */
    public function add(string $title, array $settings): int
    {
        global $wpdb;

        $added = $wpdb->insert(Tables::documents(), [
            'title' => $title,
            'settings' => Tables::encode($settings),
            'created_at' => Tables::now(),
            'updated_at' => Tables::now(),
        ]);

        return $added === false ? StorageError::raise('Adding a document') : (int) $wpdb->insert_id;
    }

    /**
     * @return array{id: int, title: string, root_id: int, settings: array<string, mixed>}|null
     */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Tables::documents(), $id), ARRAY_A);

        return is_array($row) ? [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'root_id' => (int) $row['root_id'],
            'settings' => Tables::decode((string) $row['settings']),
        ] : null;
    }

    /**
     * Documents with the number of their pages, the latest first.
     *
     * @return list<array{id: int, title: string, updated: int, pages: int, published: int, state: ?ImportState}>
     */
    public function list(int $offset, int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.id, d.title, d.updated_at,
                (SELECT COUNT(*) FROM %i g INNER JOIN %i p ON p.ID = g.page_id WHERE g.document_id = d.id AND g.is_missing = 0 AND p.post_status <> 'trash') AS pages,
                (SELECT COUNT(*) FROM %i g INNER JOIN %i p ON p.ID = g.page_id WHERE g.document_id = d.id AND g.is_missing = 0 AND p.post_status = 'publish') AS published,
                (SELECT i.state FROM %i i WHERE i.document_id = d.id AND i.state NOT IN ('undone', 'reading', 'preview') ORDER BY i.id DESC LIMIT 1) AS state
            FROM %i d ORDER BY d.updated_at DESC, d.id DESC LIMIT %d, %d",
            Tables::pages(),
            $wpdb->posts,
            Tables::pages(),
            $wpdb->posts,
            Tables::imports(),
            Tables::documents(),
            $offset,
            $limit,
        ), ARRAY_A);

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'updated' => (int) strtotime($row['updated_at'] . ' UTC'),
            'pages' => (int) $row['pages'],
            'published' => (int) $row['published'],
            'state' => ImportState::tryFrom((string) $row['state']),
        ], is_array($rows) ? array_values($rows) : []);
    }

    public function count(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::documents()));
    }

    /**
     * @return array<string, int> Number of pages by status.
     */
    public function statuses(int $id): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT p.post_status AS status, COUNT(*) AS pages FROM %i g INNER JOIN %i p ON p.ID = g.page_id WHERE g.document_id = %d AND g.is_missing = 0 GROUP BY p.post_status',
            Tables::pages(),
            $wpdb->posts,
            $id,
        ), ARRAY_A);

        return array_map(intval(...), array_column(is_array($rows) ? $rows : [], 'pages', 'status'));
    }

    /**
     * Pages of a document in the order of the text.
     *
     * @param bool $isMissing Those that are not in the last version of the file.
     *
     * @return array<int, int> Page by position.
     */
    public function pages(int $id, bool $isMissing = false): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT g.position, g.page_id FROM %i g INNER JOIN %i p ON p.ID = g.page_id WHERE g.document_id = %d AND g.is_missing = %d AND p.post_status <> 'trash' ORDER BY g.position",
            Tables::pages(),
            $wpdb->posts,
            $id,
            (int) $isMissing,
        ), ARRAY_A);

        return array_map(intval(...), array_column(is_array($rows) ? $rows : [], 'page_id', 'position'));
    }

    /**
     * Drafts and pages waiting for review, in the order of the text.
     *
     * @return array<int, int> Page by position.
     */
    public function drafts(int $id, int $afterPosition, int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT g.position, g.page_id FROM %i g INNER JOIN %i p ON p.ID = g.page_id WHERE g.document_id = %d AND g.is_missing = 0 AND g.position > %d AND p.post_status IN ('draft', 'pending') ORDER BY g.position LIMIT %d",
            Tables::pages(),
            $wpdb->posts,
            $id,
            $afterPosition,
            $limit,
        ), ARRAY_A);

        return array_map(intval(...), array_column(is_array($rows) ? $rows : [], 'page_id', 'position'));
    }

    public function link(int $id): ?DocumentLink
    {
        global $wpdb;

        $link = Tables::decode((string) $wpdb->get_var($wpdb->prepare('SELECT link FROM %i WHERE id = %d', Tables::documents(), $id)));

        return $link === [] ? null : DocumentLink::fromArray($link);
    }

    /**
     * @param int|null $checkAt Unix time of the next check, by the period when null.
     */
    public function setLink(int $id, DocumentLink $link, ?int $checkAt = null): void
    {
        global $wpdb;

        $checkAt = $link->period === CheckPeriod::Never ? null : $checkAt ?? ($link->checkedAt > 0 ? $link->checkedAt : time()) + $link->period->seconds();
        $saved = $wpdb->update(Tables::documents(), [
            'link' => Tables::encode($link->toArray()),
            'check_at' => $checkAt === null ? null : gmdate('Y-m-d H:i:s', $checkAt),
        ], ['id' => $id]);

        if ($saved === false) {
            StorageError::raise('Saving a link');
        }
    }

    public function isAnyWatched(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE check_at IS NOT NULL LIMIT 1', Tables::documents())) !== null;
    }

    public function hasDue(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE check_at <= %s LIMIT 1', Tables::documents(), Tables::now())) !== null;
    }

    /**
     * A document whose link has to be checked. Two runs at once never get the
     * same one, and one that died gives it back after the given seconds.
     */
    public function takeDue(int $seconds): ?int
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT id, check_at FROM %i WHERE check_at <= %s ORDER BY check_at LIMIT 1', Tables::documents(), Tables::now()), ARRAY_A);

        if (! is_array($row)) {
            return null;
        }

        $taken = $wpdb->update(Tables::documents(), ['check_at' => gmdate('Y-m-d H:i:s', time() + $seconds)], $row);

        return $taken === 1 ? (int) $row['id'] : null;
    }

    /** Two updates of one document cannot start at once. Works inside a transaction. */
    public function lock(int $id): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::documents(), $id));
    }

    /** With everything known about it. The pages themselves stay. */
    public function forget(int $id): void
    {
        global $wpdb;

        // A new version waiting in the preview becomes a new document.
        foreach ([ImportState::Reading, ImportState::Preview] as $state) {
            $wpdb->update(Tables::imports(), ['document_id' => 0], ['document_id' => $id, 'state' => $state->value]);
        }
        // SQLite cannot delete with a join.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE import_id IN (SELECT id FROM %i WHERE document_id = %d)', Tables::items(), Tables::imports(), $id));
        $wpdb->delete(Tables::imports(), ['document_id' => $id]);
        $wpdb->delete(Tables::pages(), ['document_id' => $id]);
        $wpdb->delete(Tables::documents(), ['id' => $id]);
    }

    public function setRoot(int $id, int $pageId): void
    {
        global $wpdb;

        if ($wpdb->update(Tables::documents(), ['root_id' => $pageId, 'updated_at' => Tables::now()], ['id' => $id]) === false) {
            StorageError::raise('Updating a document');
        }
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function update(int $id, string $title, array $settings): void
    {
        global $wpdb;

        if ($wpdb->update(Tables::documents(), ['title' => $title, 'settings' => Tables::encode($settings), 'updated_at' => Tables::now()], ['id' => $id]) === false) {
            StorageError::raise('Updating a document');
        }
    }

    /** The section will not come back by itself with the next version of the file. */
    public function skip(int $id, string $title): void
    {
        $document = $this->find($id);

        if ($document !== null) {
            $skipped = $document['settings']['skipped'] ?? [];
            $document['settings']['skipped'] = array_values(array_unique([...(is_array($skipped) ? $skipped : []), $title]));
            $this->update($id, $document['title'], $document['settings']);
        }
    }

    public function savePage(PageRecord $page): void
    {
        global $wpdb;

        $content = array_diff_key($page->toArray(), array_flip(['pageId', 'documentId', 'position', 'title', 'sourceHash', 'savedHash', 'isMissing']));
        $saved = $wpdb->replace(Tables::pages(), [
            'page_id' => $page->pageId,
            'document_id' => $page->documentId,
            'position' => $page->position,
            'title' => $page->title,
            'content' => Tables::encode($content),
            'source_hash' => $page->sourceHash,
            'saved_hash' => $page->savedHash,
            'is_missing' => (int) $page->isMissing,
        ]);

        if ($saved === false) {
            StorageError::raise('Saving a page record');
        }
    }

    public function page(int $pageId): ?PageRecord
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE page_id = %d', Tables::pages(), $pageId), ARRAY_A);

        return is_array($row) ? self::record($row) : null;
    }

    /**
     * Everything known about the pages, also those deleted on the site or missing in the file.
     *
     * @return list<PageRecord>
     */
    public function records(int $id): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE document_id = %d ORDER BY is_missing, position', Tables::pages(), $id), ARRAY_A);

        return array_map(self::record(...), is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @param list<int> $pages
     */
    public function markMissing(array $pages, bool $isMissing): void
    {
        global $wpdb;

        foreach ($pages as $page) {
            $wpdb->update(Tables::pages(), ['is_missing' => (int) $isMissing], ['page_id' => $page]);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row): PageRecord
    {
        return PageRecord::fromArray([
            'pageId' => $row['page_id'],
            'documentId' => $row['document_id'],
            'position' => $row['position'],
            'title' => $row['title'],
            'sourceHash' => $row['source_hash'],
            'savedHash' => $row['saved_hash'],
            'isMissing' => $row['is_missing'],
        ] + Tables::decode(is_string($row['content']) ? $row['content'] : ''));
    }

    public function deletePage(int $pageId): void
    {
        global $wpdb;

        $wpdb->delete(Tables::pages(), ['page_id' => $pageId]);
    }

    public function countPages(int $documentId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE document_id = %d', Tables::pages(), $documentId));
    }
}
