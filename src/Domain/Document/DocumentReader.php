<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

use Fluko\DocImport\Domain\Docx\DocumentError;

defined('ABSPATH') || exit;

/**
 * Reads a file into blocks. It can stop after any piece and go on in another
 * request: what the rest depends on is in state(), and everything read so far
 * in takeBlocks().
 */
interface DocumentReader
{
    /**
     * @param callable(): bool $isSpent Asked after every piece.
     *
     * @return bool True when the whole file is read.
     *
     * @throws DocumentError
     */
    public function advance(callable $isSpent): bool;

    /**
     * Blocks read since the last call.
     *
     * @return list<Block>
     */
    public function takeBlocks(): array;

    /**
     * @return array<string, mixed>
     */
    public function state(): array;

    /**
     * @param list<Block> $blocks All of them, from the first call to the last.
     */
    public function document(array $blocks): Document;
}
