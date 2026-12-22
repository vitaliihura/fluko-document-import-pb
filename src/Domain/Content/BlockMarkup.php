<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Table;
use Fluko\DocImport\Domain\Document\TableRow;

defined('ABSPATH') || exit;

/** Blocks written exactly the way the editor saves them, or it reports them as broken. */
final class BlockMarkup
{
    public static function paragraph(string $html, string $anchor = ''): string
    {
        return self::block('paragraph', [], '<p' . self::id($anchor) . '>' . $html . '</p>');
    }

    public static function heading(int $level, string $html, string $anchor): string
    {
        return self::block('heading', $level === 2 ? [] : ['level' => $level], '<h' . $level . self::id($anchor) . ' class="wp-block-heading">' . $html . '</h' . $level . '>');
    }

    /**
     * @param list<string> $paragraphs Ready blocks.
     */
    public static function quote(array $paragraphs, string $anchor): string
    {
        return self::block('quote', [], '<blockquote' . self::id($anchor) . ' class="wp-block-quote">' . implode("\n\n", $paragraphs) . '</blockquote>');
    }

    public static function code(string $html, string $anchor): string
    {
        return self::block('code', [], '<pre' . self::id($anchor) . ' class="wp-block-code"><code>' . $html . '</code></pre>');
    }

    /**
     * @param string $id  Number of the attachment or a marker for it.
     * @param string $url Address of the picture or a marker for it.
     */
    public static function image(string $id, string $url, string $alt, string $caption, string $anchor): string
    {
        return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->' . "\n"
            . '<figure' . self::id($anchor) . ' class="wp-block-image size-large"><img src="' . $url . '" alt="' . Html::attribute($alt) . '" class="wp-image-' . $id . '"/>'
            . self::caption($caption) . "</figure>\n<!-- /wp:image -->";
    }

    public static function table(Table $table, string $anchor): string
    {
        $headers = self::headerRows($table);
        $html = '';

        foreach ($table->rows as $index => $row) {
            $html .= match (true) {
                $index === 0 => $headers > 0 ? '<thead>' : '<tbody>',
                $index === $headers => '</thead><tbody>',
                default => '',
            };
            $html .= self::row($row, $index < $headers ? 'th' : 'td');
        }

        $html .= count($table->rows) > $headers ? '</tbody>' : '</thead>';

        // Columns of equal width, the default, do not suit tables from documents.
        return self::block('table', ['hasFixedLayout' => false], '<figure' . self::id($anchor) . ' class="wp-block-table"><table>' . $html . '</table>' . self::caption($table->caption) . '</figure>');
    }

    /**
     * @param array<string, scalar> $attributes
     */
    public static function block(string $name, array $attributes, string $html): string
    {
        $json = $attributes === [] ? '' : json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ' ';

        return "<!-- wp:$name $json-->\n$html\n<!-- /wp:$name -->";
    }

    public static function id(string $anchor): string
    {
        return $anchor === '' ? '' : ' id="' . $anchor . '"';
    }

    private static function caption(string $html): string
    {
        return $html === '' ? '' : '<figcaption class="wp-element-caption">' . $html . '</figcaption>';
    }

    /** Header rows at the top, none when a merged cell runs from them into the body. */
    private static function headerRows(Table $table): int
    {
        $headers = 0;

        while (($table->rows[$headers] ?? null)?->isHeader === true) {
            $headers++;
        }

        for ($index = 0; $index < $headers; $index++) {
            foreach ($table->rows[$index]->cells() as $cell) {
                if ($index + $cell->rows > $headers) {
                    return 0;
                }
            }
        }

        return $headers;
    }

    private static function row(TableRow $row, string $tag): string
    {
        $html = '';

        foreach ($row->cells() as $cell) {
            $html .= "<$tag" . ($cell->columns > 1 ? ' colspan="' . $cell->columns . '"' : '') . ($cell->rows > 1 ? ' rowspan="' . $cell->rows . '"' : '') . ">$cell->html</$tag>";
        }

        return "<tr>$html</tr>";
    }
}
