<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\Paragraph;
use Fluko\DocImport\Domain\Document\ParagraphKind;

defined('ABSPATH') || exit;

/**
 * Documents written without heading styles often mark their parts with short
 * bold lines. Only used when the user asks for it.
 */
final class BoldHeadings
{
    private const LONGEST = 120;

    public static function count(Document $document): int
    {
        return count(array_filter($document->blocks, self::isHeading(...)));
    }

    /** One level under the real headings. */
    public static function level(Document $document): int
    {
        $levels = array_map(static fn(Heading $heading): int => $heading->level, $document->headings());

        return $levels === [] ? 1 : min(9, max($levels) + 1);
    }

    public static function promote(Document $document): Document
    {
        $level = self::level($document);

        return $document->withBlocks(array_map(
            static fn(Block $block): Block => $block instanceof Paragraph && self::isHeading($block)
                ? new Heading($level, (string) preg_replace('~</?strong>|\s*:\s*(?=</strong>$)~u', '', $block->html))
                : $block,
            $document->blocks,
        ));
    }

    private static function isHeading(Block $block): bool
    {
        if (! $block instanceof Paragraph || $block->kind !== ParagraphKind::Text) {
            return false;
        }

        $html = Marker::replace($block->html, static fn(): string => '');
        $text = Marker::plain($html);

        return preg_match('~^<strong>(?:(?!</?strong>|<br>).)+</strong>$~su', trim($html)) === 1
            && preg_match('/[\p{L}\p{N}]/u', $text) === 1
            && mb_strlen($text) <= self::LONGEST
            && preg_match('/[.,;]$/', $text) !== 1;
    }
}
