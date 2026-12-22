<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;

defined('ABSPATH') || exit;

/** An import that begins with a link instead of an uploaded file. */
final class LinkImport
{
    public function __construct(
        private readonly LinkDownloader $downloader,
        private readonly ImportStarter $starter,
        private readonly DocumentRepository $documents,
    ) {}

    /**
     * @param string $url Empty for the link the document already has.
     *
     * @return int|null Number of the import, null when the file is the one the pages were made from.
     *
     * @throws DocumentError
     * @throws ImportError
     */
    public function begin(string $url, int $userId, int $documentId = 0): ?int
    {
        $link = $documentId > 0 ? $this->documents->link($documentId) : null;
        $url = $url === '' ? $link->url ?? '' : $url;
        $file = $this->downloader->fetch($url);

        if ($link !== null && $link->url === $url && $link->applied === $file->mark) {
            $this->starter->drop($file->workFile);

            return null;
        }

        return $this->starter->add($file->workFile, $file->name, $userId, $documentId, ['link' => $url, 'mark' => $file->mark]);
    }
}
