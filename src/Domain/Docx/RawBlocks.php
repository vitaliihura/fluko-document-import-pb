<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Caption;
use Fluko\DocImport\Domain\Document\DocumentCodec;
use Fluko\DocImport\Domain\Document\ListStyle;

defined('ABSPATH') || exit;

/** Blocks that live only while a file is being read, as plain arrays. */
final class RawBlocks
{
    /**
     * @return non-empty-list<mixed>
     */
    public static function encode(Block $block): array
    {
        return match (true) {
            $block instanceof RawRow => ['row', (int) $block->isHeader, $block->packed],
            $block instanceof TableEnd => ['end'],
            $block instanceof Note => ['note', $block->id, $block->html],
            $block instanceof Caption => ['caption', $block->html],
            $block instanceof NumberedParagraph => ['number', $block->html, $block->position->list, $block->position->depth, $block->position->style?->value, $block->position->number, $block->position->label],
            default => DocumentCodec::block($block),
        };
    }

    public static function decode(mixed $data): Block
    {
        $data = is_array($data) ? $data : [];
        $string = static fn(int $index): string => is_string($data[$index] ?? null) ? $data[$index] : '';
        $int = static fn(int $index): int => is_int($data[$index] ?? null) ? $data[$index] : 0;

        return match ($string(0)) {
            'row' => RawRow::unpack($string(2), $int(1) === 1),
            'end' => new TableEnd(),
            'note' => new Note($string(1), $string(2)),
            'caption' => new Caption($string(1)),
            'number' => new NumberedParagraph(new ListPosition($string(2), $int(3), ListStyle::tryFrom($string(4)), $int(5), $string(6)), $string(1)),
            default => DocumentCodec::toBlock($data),
        };
    }
}
