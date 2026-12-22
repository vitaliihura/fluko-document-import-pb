<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\ListItem;
use Fluko\DocImport\Domain\Document\ListStyle;

defined('ABSPATH') || exit;

/** Turns list items that follow each other into nested list blocks. */
final class ListMarkup
{
    /**
     * @param list<ListItem>             $items
     * @param callable(ListItem): string $anchor
     */
    public static function of(array $items, callable $anchor): string
    {
        return self::lists($items, self::depths($items), 0, $anchor);
    }

    /**
     * Word lets a list start at any depth and skip some, a page does not.
     *
     * @param list<ListItem> $items
     *
     * @return list<int>
     */
    private static function depths(array $items): array
    {
        $open = [];
        $depths = [];

        foreach ($items as $item) {
            while ($open !== [] && $open[count($open) - 1] >= $item->depth) {
                array_pop($open);
            }

            $open[] = $item->depth;
            $depths[] = count($open) - 1;
        }

        return $depths;
    }

    /**
     * @param list<ListItem>             $items
     * @param list<int>                  $depths
     * @param callable(ListItem): string $anchor
     */
    private static function lists(array $items, array $depths, int $depth, callable $anchor): string
    {
        $first = [];
        $html = [];
        $previous = null;

        for ($index = 0, $count = count($items); $index < $count; $index = $next) {
            $item = $items[$index];
            $next = $index + 1;

            while ($next < $count && $depths[$next] > $depth) {
                $next++;
            }

            if ($previous === null || ! self::continues($previous, $item)) {
                $first[] = $item;
                $html[] = [];
            }

            $children = array_slice($items, $index + 1, $next - $index - 1);
            $inner = $children === [] ? '' : self::lists($children, array_slice($depths, $index + 1, $next - $index - 1), $depth + 1, $anchor);
            $html[count($html) - 1][] = BlockMarkup::block('list-item', [], '<li' . BlockMarkup::id($anchor($item)) . '>' . $item->html . $inner . '</li>');
            $previous = $item;
        }

        return implode("\n\n", array_map(static fn(ListItem $item, array $lines): string => self::markup($item, implode("\n\n", $lines)), $first, $html));
    }

    private static function continues(ListItem $previous, ListItem $item): bool
    {
        return $previous->style === $item->style
            && ($item->style === ListStyle::Bullet || ($previous->list === $item->list && $item->number === $previous->number + 1));
    }

    private static function markup(ListItem $first, string $items): string
    {
        if ($first->style === ListStyle::Bullet) {
            return BlockMarkup::block('list', [], '<ul class="wp-block-list">' . $items . '</ul>');
        }

        $attributes = ['ordered' => true];
        $html = '<ol';

        if ($first->style !== ListStyle::Decimal) {
            $attributes['type'] = $first->style->value;
        }

        if ($first->number !== 1) {
            $attributes['start'] = $first->number;
            $html .= ' start="' . $first->number . '"';
        }

        if ($first->style !== ListStyle::Decimal) {
            $html .= ' style="list-style-type:' . $first->style->value . '"';
        }

        return BlockMarkup::block('list', $attributes, $html . ' class="wp-block-list">' . $items . '</ol>');
    }
}
