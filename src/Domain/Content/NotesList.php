<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Marker;

defined('ABSPATH') || exit;

/** Notes as a plain list, for types of content without the footnotes of WordPress. */
final class NotesList
{
    /** @param string $html Text with references in the format of the footnotes block. */
    public static function references(string $html): string
    {
        return Marker::rewrite('~<sup data-fn="[^"]*" class="fn">(.*?)</sup>~su', static fn(array $match): string => '<sup>' . $match[1] . '</sup>', $html);
    }

    /**
     * @param list<array{id: string, content: string}> $notes
     */
    public static function markup(array $notes): string
    {
        $items = array_map(static fn(array $note): string => BlockMarkup::block('list-item', [], '<li id="' . $note['id'] . '">' . $note['content'] . '</li>'), $notes);

        return BlockMarkup::block('list', ['ordered' => true], '<ol class="wp-block-list">' . implode("\n\n", $items) . '</ol>');
    }
}
