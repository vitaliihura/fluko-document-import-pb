<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** A document as plain arrays, to keep it in a file between requests. */
final class DocumentCodec
{
    /**
     * @return non-empty-list<mixed>
     */
    public static function block(Block $block): array
    {
        return match (true) {
            $block instanceof Heading => ['h', $block->level, $block->html, $block->number],
            $block instanceof Paragraph => ['p', $block->html, $block->kind->value],
            $block instanceof ListItem => ['l', $block->list, $block->depth, $block->style->value, $block->number, $block->html],
            $block instanceof Image => ['i', $block->part, $block->type, $block->alt, $block->caption],
            $block instanceof Table => ['t', $block->caption, array_map(static fn(TableRow $row): array => [(int) $row->isHeader, $row->packed], $block->rows)],
            default => throw new \LogicException('Unknown block ' . $block::class),
        };
    }

    public static function toBlock(mixed $data): Block
    {
        $data = is_array($data) ? $data : [];
        $string = static fn(int $index): string => is_string($data[$index] ?? null) ? $data[$index] : '';
        $int = static fn(int $index): int => is_int($data[$index] ?? null) ? $data[$index] : 0;

        return match ($string(0)) {
            'h' => new Heading($int(1), $string(2), $string(3)),
            'p' => new Paragraph($string(1), ParagraphKind::from($string(2))),
            'l' => new ListItem($string(1), $int(2), ListStyle::from($string(3)), $int(4), $string(5)),
            'i' => new Image($string(1), $string(2), $string(3), $string(4)),
            't' => new Table(self::rows($data[2] ?? null), $string(1)),
            default => throw new \UnexpectedValueException('Unknown block in a saved document.'),
        };
    }

    /**
     * Everything except the blocks.
     *
     * @return array<string, mixed>
     */
    public static function header(Document $document): array
    {
        return [
            'title' => $document->title,
            'notes' => $document->notes,
            'images' => array_map(self::block(...), $document->inlineImages),
            'losses' => array_map(self::loss(...), $document->losses),
            'targets' => $document->linkTargets,
        ];
    }

    /**
     * @param array<array-key, mixed> $header
     * @param list<Block>             $blocks
     */
    public static function document(array $header, array $blocks): Document
    {
        return new Document(
            is_string($header['title'] ?? null) ? $header['title'] : '',
            $blocks,
            self::texts($header['notes'] ?? null),
            self::images($header['images'] ?? null),
            self::losses($header['losses'] ?? null),
            self::strings($header['targets'] ?? null),
        );
    }

    /**
     * @return array{string, string, string}
     */
    public static function loss(Loss $loss): array
    {
        return [$loss->kind->value, $loss->section, $loss->sample];
    }

    public static function toLoss(mixed $data): Loss
    {
        [$kind, $section, $sample] = self::strings($data) + ['', '', ''];

        return new Loss(LossKind::from($kind), $section, $sample);
    }

    /**
     * @return list<Loss>
     */
    public static function losses(mixed $data): array
    {
        return array_map(self::toLoss(...), is_array($data) ? array_values($data) : []);
    }

    /**
     * @return list<Image>
     */
    public static function images(mixed $data): array
    {
        return array_values(array_filter(
            array_map(self::toBlock(...), is_array($data) ? array_values($data) : []),
            static fn(Block $block): bool => $block instanceof Image,
        ));
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $data): array
    {
        return array_values(array_filter(is_array($data) ? $data : [], is_string(...)));
    }

    /**
     * @return array<string, string>
     */
    private static function texts(mixed $data): array
    {
        $texts = [];

        foreach (is_array($data) ? $data : [] as $key => $text) {
            if (is_string($text)) {
                $texts[(string) $key] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return list<TableRow>
     */
    private static function rows(mixed $data): array
    {
        $rows = [];

        foreach (is_array($data) ? $data : [] as $row) {
            if (is_array($row) && is_string($row[1] ?? null)) {
                $rows[] = TableRow::unpack($row[1], ($row[0] ?? 0) === 1);
            }
        }

        return $rows;
    }
}
