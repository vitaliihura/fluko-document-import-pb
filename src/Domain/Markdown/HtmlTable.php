<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Markdown;

defined('ABSPATH') || exit;

/** Cells of a table written as HTML. */
final class HtmlTable
{
    /**
     * @return list<array{isHeader: bool, cells: list<array{html: string, columns: int, rows: int}>}>
     */
    public static function rows(string $html): array
    {
        $document = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $rows = [];
        $isHeader = true;

        foreach ($document->getElementsByTagName('tr') as $row) {
            $cells = [];
            $names = [];

            foreach ($row->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array($cell->localName, ['td', 'th'], true)) {
                    $names[$cell->localName] = true;
                    $cells[] = [
                        'html' => self::content($cell),
                        'columns' => max(1, min(1000, (int) $cell->getAttribute('colspan'))),
                        'rows' => max(1, min(65534, (int) $cell->getAttribute('rowspan'))),
                    ];
                }
            }

            // A name at the side of a row does not make the row a header.
            $isHeader = $isHeader && ! isset($names['td']);

            if ($cells !== []) {
                $rows[] = ['isHeader' => $isHeader, 'cells' => $cells];
            }
        }

        return $rows;
    }

    private static function content(\DOMElement $cell): string
    {
        $html = '';

        foreach ($cell->childNodes as $child) {
            $html .= (string) $cell->ownerDocument?->saveHTML($child);
        }

        // Paragraphs and lists of a cell become lines, a cell holds only text.
        $html = (string) preg_replace(['/\s+/', '~\s*(?:</?(?:p|div|li|ul|ol|tr|table)\b[^>]*>\s*)+~i'], [' ', '<br>'], trim($html));

        return (string) preg_replace('~^(?:<br>)+|(?:<br>)+$~', '', $html);
    }
}
