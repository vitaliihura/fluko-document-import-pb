<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Docx\DocumentIssue;
use Fluko\DocImport\Domain\Docx\Package;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Domain\Import\Progress;
use Fluko\DocImport\Domain\SourceFormat;
use Fluko\DocImport\Infrastructure\Storage\ImportRecord;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * Reads an uploaded file in short steps. The place is saved every second, so
 * a request killed by the server costs a second of work and not the file.
 */
final class FileReading
{
    private const SAVE_SECONDS = 1.0;
    /** Requests in a row that died at the same place. */
    private const FAILURES = 5;

    public function __construct(
        private readonly ImportRepository $imports,
        private readonly WorkFolder $folder,
        private readonly DocumentStore $store,
        private readonly ImportLock $lock,
        private readonly Logger $logger,
    ) {}

    /**
     * @throws DocumentError
     * @throws ImportError
     */
    public function step(int $importId, ?Budget $budget = null): Progress
    {
        $import = $this->imports->find($importId) ?? ImportError::raise(ImportIssue::NotFound);

        return $import->state !== ImportState::Reading
            ? new Progress($import->state, 1, 1, false)
            : $this->lock->hold(
                $importId,
                fn(): Progress => $this->work($import, $budget ?? new Budget()),
                fn(): Progress => $this->progress($import, true),
            );
    }

    public function progress(ImportRecord $import, bool $isBusy = false): Progress
    {
        ['paragraphs' => $done, 'total' => $total] = $this->store->state($import->workFile)['reader'] + ['paragraphs' => 0, 'total' => 0];

        return new Progress($import->state, is_int($done) ? $done : 0, max(is_int($total) ? $total : 0, is_int($done) ? $done : 0), $isBusy);
    }

    /**
     * @throws DocumentError
     */
    private function work(ImportRecord $import, Budget $budget): Progress
    {
        wp_raise_memory_limit('admin');
        $file = $import->workFile;
        $state = $this->store->state($file);

        if ($state['failures'] >= self::FAILURES) {
            $this->store->setFailures($file, 0);
            $this->logger->error('The server stops the reading of a file at the same place.', ['import' => $import->id]);
            DocumentError::raise(DocumentIssue::Stuck);
        }

        // Stays when the server kills the request, the first save resets it.
        $this->store->setFailures($file, $state['failures'] + 1);

        try {
            $reader = SourceFormat::reader(Package::open($this->folder->path($file)), $state['reader']);

            do {
                $saveAt = microtime(true) + self::SAVE_SECONDS;
                $isDone = $reader->advance(static fn(): bool => microtime(true) >= $saveAt || $budget->isSpent());
                $this->store->add($file, $reader->takeBlocks(), $reader->state());
            } while (! $isDone && ! $budget->isSpent());

            // Also marks the import as alive for the cleanup.
            $this->imports->setState($import->id, ImportState::Reading);

            if (! $isDone) {
                return $this->progress($import);
            }

            $document = $reader->document($this->store->blocks($file));

            if ($document->blocks === []) {
                DocumentError::raise(DocumentIssue::NoText);
            }
        } catch (DocumentError $error) {
            // Nothing will come of this file, the user gets the reason right away.
            $this->folder->delete($file);
            $this->imports->delete($import->id);

            throw $error;
        }

        $this->store->save($file, $document);
        $this->imports->setState($import->id, ImportState::Preview);

        return new Progress(ImportState::Preview, 1, 1, false);
    }
}
