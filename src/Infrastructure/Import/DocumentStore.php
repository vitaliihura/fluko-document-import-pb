<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\DocumentCodec;
use Fluko\DocImport\Domain\Docx\RawBlocks;

defined('ABSPATH') || exit;

/**
 * What has been read from a file, next to the file itself. While the reading
 * goes on: the state of the reader and the blocks one per line. After it: the
 * finished document, so no screen parses the file again.
 */
final class DocumentStore
{
    public const SUFFIXES = [self::STATE, self::BLOCKS, self::DOCUMENT];

    private const STATE = '.state';
    private const BLOCKS = '.blocks';
    private const DOCUMENT = '.json';
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(private readonly WorkFolder $folder) {}

    /**
     * @return array{failures: int, size: int<0, max>, reader: array<array-key, mixed>}
     */
    public function state(string $workFile): array
    {
        $file = $this->folder->path($workFile . self::STATE);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $state = is_array($state) ? $state : [];

        return [
            'failures' => is_int($state['failures'] ?? null) ? $state['failures'] : 0,
            'size' => is_int($state['size'] ?? null) ? max(0, $state['size']) : 0,
            'reader' => is_array($state['reader'] ?? null) ? $state['reader'] : [],
        ];
    }

    /** Counts requests that began and did not live to save anything. */
    public function setFailures(string $workFile, int $failures): void
    {
        $this->put($workFile . self::STATE, (string) wp_json_encode(['failures' => $failures] + $this->state($workFile), self::JSON));
    }

    /**
     * Blocks go first: when the request dies in between, the old state cuts
     * them off next time.
     *
     * @param list<Block>          $blocks
     * @param array<string, mixed> $reader
     */
    public function add(string $workFile, array $blocks, array $reader): void
    {
        $lines = '';

        foreach ($blocks as $block) {
            $lines .= wp_json_encode(RawBlocks::encode($block), self::JSON) . "\n";
        }

        $size = $this->state($workFile)['size'];
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem cannot append.
        $file = fopen($this->folder->path($workFile . self::BLOCKS), 'c+b');

        if ($file === false || ! ftruncate($file, $size) || fseek($file, $size) !== 0 || fwrite($file, $lines) !== strlen($lines) || ! fclose($file)) {
            throw new \RuntimeException('The text of a document could not be saved.');
        }

        // phpcs:enable
        $this->put($workFile . self::STATE, (string) wp_json_encode(['failures' => 0, 'size' => $size + strlen($lines), 'reader' => $reader], self::JSON));
    }

    /**
     * @return list<Block>
     */
    public function blocks(string $workFile): array
    {
        $blocks = [];

        foreach ($this->lines($workFile . self::BLOCKS) as $line) {
            $blocks[] = RawBlocks::decode($line);
        }

        return $blocks;
    }

    public function save(string $workFile, Document $document): void
    {
        $lines = [wp_json_encode(DocumentCodec::header($document), self::JSON)];

        foreach ($document->blocks as $block) {
            $lines[] = wp_json_encode(DocumentCodec::block($block), self::JSON);
        }

        $this->put($workFile . self::DOCUMENT, implode("\n", $lines) . "\n");

        foreach ([self::BLOCKS, self::STATE] as $suffix) {
            wp_delete_file($this->folder->path($workFile . $suffix));
        }
    }

    public function load(string $workFile): ?Document
    {
        $header = null;
        $blocks = [];

        foreach ($this->lines($workFile . self::DOCUMENT) as $line) {
            if ($header === null) {
                $header = is_array($line) ? $line : [];
            } else {
                $blocks[] = DocumentCodec::toBlock($line);
            }
        }

        return $header === null ? null : DocumentCodec::document($header, $blocks);
    }

    /**
     * @return \Generator<int, mixed>
     */
    private function lines(string $name): \Generator
    {
        $path = $this->folder->path($name);

        if (! is_file($path)) {
            return;
        }

        foreach (new \SplFileObject($path) as $line) {
            if (is_string($line) && $line !== '') {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
    }

    /** All or nothing: a half of a state would lose the whole reading. */
    private function put(string $name, string $content): void
    {
        $path = $this->folder->path($name);

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- own folder in uploads.
        if (file_put_contents($path . '.new', $content) !== strlen($content) || ! rename($path . '.new', $path)) {
            throw new \RuntimeException('The state of a reading could not be saved.');
        }
        // phpcs:enable
    }
}
