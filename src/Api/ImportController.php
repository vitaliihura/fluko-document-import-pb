<?php

declare(strict_types=1);

namespace Fluko\DocImport\Api;

use Fluko\DocImport\Admin\Labels;
use Fluko\DocImport\Domain\Content\TreeEdits;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Import\ImportOptions;
use Fluko\DocImport\Domain\Import\PageStatus;
use Fluko\DocImport\Domain\Import\Progress;
use Fluko\DocImport\Domain\Link\CheckPeriod;
use Fluko\DocImport\Domain\Link\WatchMode;
use Fluko\DocImport\Infrastructure\Import\Budget;
use Fluko\DocImport\Infrastructure\Import\FileReading;
use Fluko\DocImport\Infrastructure\Import\ContentTypes;
use Fluko\DocImport\Infrastructure\Import\ImportError;
use Fluko\DocImport\Infrastructure\Import\ImportIssue;
use Fluko\DocImport\Infrastructure\Import\ImportRunner;
use Fluko\DocImport\Infrastructure\Import\ImportStarter;
use Fluko\DocImport\Infrastructure\Import\ImportUndo;
use Fluko\DocImport\Infrastructure\Import\LinkImport;
use Fluko\DocImport\Infrastructure\Import\LinkWatch;
use Fluko\DocImport\Infrastructure\Import\PageComparison;
use Fluko\DocImport\Infrastructure\Import\Publisher;
use Fluko\DocImport\Infrastructure\Import\WorkFolder;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Kernel\Log\Logger;
use Fluko\DocImport\Kernel\Module;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Everything the import screens do. A file: POST files piece by piece.
 * Requests about an import: POST imports, POST ID/read, GET ID/compare, POST ID/start, GET ID, POST ID/step, GET and
 * POST ID/undo, DELETE ID. Requests about a document: POST documents/ID/publish and
 * POST documents/ID/link with the settings of the checks. POST links downloads a file instead of taking an uploaded one.
 */
final class ImportController implements Module
{
    /** Short enough for the progress on the screen to move. */
    private const STEP_SECONDS = 3;
    private const ID = '(?P<id>\\d+)';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly WorkFolder $folder,
        private readonly ImportStarter $starter,
        private readonly FileReading $reading,
        private readonly ImportRunner $runner,
        private readonly ImportUndo $undo,
        private readonly Publisher $publisher,
        private readonly PageComparison $comparison,
        private readonly LinkImport $links,
        private readonly LinkWatch $watch,
        private readonly DocumentRepository $documents,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        $this->route('/files', 'POST', $this->receive(...), [
            'key' => ['type' => 'string', 'default' => ''],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ]);
        $this->route('/imports', 'POST', $this->add(...), [
            'key' => ['type' => 'string', 'required' => true],
            'name' => ['type' => 'string', 'required' => true],
            'document' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ]);
        $this->route('/links', 'POST', $this->download(...), [
            'url' => ['type' => 'string', 'default' => ''],
            'document' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ]);
        $this->route('/documents/' . self::ID . '/link', 'POST', $this->setLink(...), [
            'period' => ['type' => 'string', 'enum' => array_column(CheckPeriod::cases(), 'value'), 'required' => true],
            'mode' => ['type' => 'string', 'enum' => array_column(WatchMode::cases(), 'value'), 'required' => true],
        ]);
        $this->route('/imports/' . self::ID, 'GET', fn(\WP_REST_Request $request): array => self::progress($this->runner->progress((int) $request['id'])));
        $this->route('/imports/' . self::ID, 'DELETE', $this->discard(...));
        $this->route('/imports/' . self::ID . '/read', 'POST', fn(\WP_REST_Request $request): array => self::progress($this->reading->step((int) $request['id'], new Budget(self::STEP_SECONDS))));
        $this->route('/imports/' . self::ID . '/compare', 'GET', fn(\WP_REST_Request $request): array => [
            'rows' => $this->comparison->rows((int) $request['id'], (int) $request['position'], new ImportOptions((int) $request['level'], (bool) $request['numbers'], (bool) $request['bold'])),
        ], [
            'position' => ['type' => 'integer', 'minimum' => 0, 'required' => true],
            'level' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9, 'required' => true],
            'numbers' => ['type' => 'boolean', 'default' => true],
            'bold' => ['type' => 'boolean', 'default' => false],
        ]);
        $this->route('/imports/' . self::ID . '/start', 'POST', $this->start(...), [
            'level' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9, 'required' => true],
            'numbers' => ['type' => 'boolean', 'default' => true],
            'bold' => ['type' => 'boolean', 'default' => false],
            'type' => ['type' => 'string', 'default' => 'page'],
            'parent' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            'status' => ['type' => 'string', 'enum' => array_column(PageStatus::cases(), 'value'), 'default' => PageStatus::Draft->value],
            'builder' => ['type' => 'string', 'default' => ''],
            'skipped' => ['type' => 'array', 'items' => ['type' => 'integer'], 'default' => []],
            'from_file' => ['type' => 'array', 'items' => ['type' => 'integer'], 'default' => []],
            'titles' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'default' => []],
        ]);
        $this->route('/imports/' . self::ID . '/step', 'POST', fn(\WP_REST_Request $request): array => self::progress($this->runner->step((int) $request['id'], new Budget(self::STEP_SECONDS))));
        $this->route('/imports/' . self::ID . '/undo', 'GET', fn(\WP_REST_Request $request): array => get_object_vars($this->undo->summary((int) $request['id'])));
        $this->route('/imports/' . self::ID . '/undo', 'POST', fn(\WP_REST_Request $request): array => self::progress($this->undo->step((int) $request['id'], (bool) $request['with_edited'], new Budget(self::STEP_SECONDS))), [
            'with_edited' => ['type' => 'boolean', 'default' => false],
        ]);
        $this->route('/documents/' . self::ID . '/publish', 'POST', $this->publish(...), [
            'after' => ['type' => 'integer', 'default' => -1],
        ]);
    }

    /**
     * @param callable(\WP_REST_Request): (array<string, mixed>|\WP_Error) $callback
     * @param array<string, array<string, mixed>>                          $args
     * @param non-falsy-string                                             $path
     */
    private function route(string $path, string $method, callable $callback, array $args = []): void
    {
        register_rest_route(StatusController::NAMESPACE, $path, [
            'methods' => $method,
            'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->answer($callback, $request),
            'permission_callback' => fn(): bool => current_user_can($this->info->capability),
            'args' => $args,
        ]);
    }

    /**
     * @param callable(\WP_REST_Request): (array<string, mixed>|\WP_Error) $callback
     */
    private function answer(callable $callback, \WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        // A step finishes its page even when the browser gives up waiting.
        ignore_user_abort(true);

        try {
            return rest_ensure_response($callback($request));
        } catch (DocumentError $error) {
            return self::error($error->issue->value, Labels::document($error->issue), 422);
        } catch (ImportError $error) {
            return self::error($error->issue->value, Labels::import($error->issue), $error->issue === ImportIssue::NotFound ? 404 : 409);
        } catch (\Throwable $error) {
            $this->logger->error('Import request failed.', ['hook' => 'rest:imports', 'exception' => $error]);

            return self::error('failed', __('Something went wrong. The reason is in the plugin log on the Diagnostics tab.', 'fluko-document-import'), 500);
        }
    }

    /**
     * A piece of a file. The answer tells how much has arrived, the browser
     * goes on from there whatever happened on the way.
     *
     * @return array<string, mixed>|\WP_Error
     */
    private function receive(\WP_REST_Request $request): array|\WP_Error
    {
        $file = $request->get_file_params()['piece'] ?? null;
        $piece = is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';

        if ($piece === '') {
            return self::error('no_file', __('The server did not take the file. Try again, and if it repeats, ask the hosting provider about the upload folder of PHP.', 'fluko-document-import'), 400);
        }

        $key = (string) $request['key'] ?: $this->folder->begin();
        $size = $this->folder->append($key, $piece, (int) $request['offset']);

        return $size === null ? $this->lost() : ['key' => $key, 'size' => $size];
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function add(\WP_REST_Request $request): array|\WP_Error
    {
        $file = $this->folder->received((string) $request['key']);

        if ($file === null) {
            return $this->lost();
        }

        return $this->read($this->starter->add($file, sanitize_text_field((string) $request['name']), get_current_user_id(), (int) $request['document']));
    }

    /**
     * @return array<string, mixed>
     */
    private function download(\WP_REST_Request $request): array
    {
        $id = $this->links->begin(trim((string) $request['url']), get_current_user_id(), (int) $request['document']);

        return $id === null ? ['message' => __('Nothing has changed: the pages are made from this very version of the document.', 'fluko-document-import')] : $this->read($id);
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function setLink(\WP_REST_Request $request): array|\WP_Error
    {
        $id = (int) $request['id'];
        $link = $this->documents->link($id);

        if ($link === null) {
            return self::error('not_found', Labels::import(ImportIssue::NotFound), 404);
        }

        $link = $link->with(['period' => (string) $request['period'], 'mode' => (string) $request['mode'], 'userId' => get_current_user_id(), 'failures' => 0]);
        $this->documents->setLink($id, $link, time() + $link->period->seconds());
        $this->watch->schedule();

        return ['message' => __('Saved.', 'fluko-document-import')];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $id): array
    {
        // A usual document is read right here and opens in the preview at once.
        $progress = $this->reading->step($id, new Budget(self::STEP_SECONDS));

        return ['id' => $id, 'url' => add_query_arg('import', $id, $this->info->settingsUrl())] + self::progress($progress);
    }

    private function lost(): \WP_Error
    {
        return self::error('no_file', __('The uploaded file is not on the server any more. Choose it again.', 'fluko-document-import'), 400);
    }

    /**
     * @return array<string, mixed>
     */
    private function discard(\WP_REST_Request $request): array
    {
        $this->starter->discard((int) $request['id']);

        return ['url' => $this->info->settingsUrl()];
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function start(\WP_REST_Request $request): array|\WP_Error
    {
        $type = (string) $request['type'];
        $parent = (int) $request['parent'];

        if (! isset(ContentTypes::available()[$type]) || ! ContentTypes::isParent($parent, $type)) {
            return self::error('bad_place', __('The chosen place for the document does not exist any more. Reload the page and choose another one.', 'fluko-document-import'), 400);
        }

        $titles = [];

        foreach ((array) $request['titles'] as $position => $title) {
            $titles[(int) $position] = sanitize_text_field((string) $title);
        }

        $document = $this->starter->start((int) $request['id'], new ImportOptions(
            (int) $request['level'],
            (bool) $request['numbers'],
            (bool) $request['bold'],
            $type,
            $parent,
            new TreeEdits(self::positions($request['skipped']), $titles),
            self::positions($request['from_file']),
            PageStatus::from((string) $request['status']),
            sanitize_key((string) $request['builder']),
        ));

        return ['url' => add_query_arg('document', $document, $this->info->settingsUrl())];
    }

    /**
     * @return array<string, mixed>
     */
    private function publish(\WP_REST_Request $request): array
    {
        $id = (int) $request['id'];
        $after = $this->publisher->step($id, (int) $request['after'], new Budget(self::STEP_SECONDS));

        return ['after' => $after, 'left' => Publisher::waiting($this->documents->statuses($id))];
    }

    /**
     * @return array{state: string, done: int, total: int, busy: bool}
     */
    private static function progress(Progress $progress): array
    {
        return ['state' => $progress->state->value, 'done' => $progress->done, 'total' => $progress->total, 'busy' => $progress->isBusy];
    }

    /**
     * @return array<int, true>
     */
    private static function positions(mixed $list): array
    {
        return array_fill_keys(array_map(intval(...), (array) $list), true);
    }

    private static function error(string $code, string $message, int $status): \WP_Error
    {
        return new \WP_Error('fluko_docimport_' . $code, $message, ['status' => $status]);
    }
}
