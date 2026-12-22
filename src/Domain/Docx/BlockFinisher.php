<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Caption;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\ListItem;
use Fluko\DocImport\Domain\Document\ListStyle;
use Fluko\DocImport\Domain\Document\Paragraph;
use Fluko\DocImport\Domain\Document\Table;

defined('ABSPATH') || exit;

/** Decisions that need the neighbours of a block or the whole list. */
final class BlockFinisher
{
    /**
     * @param list<Block> $blocks
     *
     * @return list<Block>
     */
    public static function finish(array $blocks): array
    {
        return self::placeCaptions(self::placeNumbers(self::placeTables($blocks)));
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<Block>
     */
    private static function placeTables(array $blocks): array
    {
        $result = [];
        $rows = [];

        foreach ($blocks as $block) {
            if ($block instanceof RawRow) {
                $rows[] = $block;
            } elseif (! $block instanceof TableEnd) {
                $result[] = $block;
            } elseif ($rows !== []) {
                $result[] = TableReader::build($rows);
                $rows = [];
            }
        }

        return $result;
    }

    /**
     * Readers refer to "clause 4.2" or "item б)", and a browser cannot print
     * such numbers. When a list has one, all its numbers become text, otherwise
     * a half of the list would look different from the other.
     *
     * @param list<Block> $blocks
     *
     * @return list<Block>
     */
    private static function placeNumbers(array $blocks): array
    {
        $asText = [];

        foreach ($blocks as $block) {
            if ($block instanceof NumberedParagraph && $block->position->style === null) {
                $asText[$block->position->list] = true;
            }
        }

        return array_map(static function (Block $block) use ($asText): Block {
            if (! $block instanceof NumberedParagraph) {
                return $block;
            }

            $position = $block->position;

            if ($position->style === null || ($position->style !== ListStyle::Bullet && isset($asText[$position->list]))) {
                return new Paragraph(Html::text($position->label) . ' ' . $block->html);
            }

            return new ListItem($position->list, $position->depth, $position->style, $position->number, $block->html);
        }, $blocks);
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<Block>
     */
    private static function placeCaptions(array $blocks): array
    {
        $result = [];
        $waiting = null;

        foreach ($blocks as $index => $block) {
            if ($block instanceof Caption) {
                $last = $result === [] ? null : $result[count($result) - 1];
                $next = $blocks[$index + 1] ?? null;

                // Under a picture, over a table, then the other way round.
                if ($last instanceof Image && $last->caption === '') {
                    $result[count($result) - 1] = $last->withCaption($block->html);
                } elseif ($next instanceof Table || $next instanceof Image) {
                    $waiting = $block->html;
                } elseif ($last instanceof Table && $last->caption === '') {
                    $result[count($result) - 1] = $last->withCaption($block->html);
                } else {
                    $result[] = new Paragraph($block->html);
                }

                continue;
            }

            if ($waiting !== null && ($block instanceof Table || $block instanceof Image)) {
                $block = $block->withCaption($waiting);
                $waiting = null;
            }

            $result[] = $block;
        }

        return $result;
    }
}
