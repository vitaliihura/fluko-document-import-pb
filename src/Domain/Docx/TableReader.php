<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\Table;
use Fluko\DocImport\Domain\Document\TableCell;
use Fluko\DocImport\Domain\Document\TableRow;

defined('ABSPATH') || exit;

/** Tables with merged cells. A cell holds lines of text and small pictures. */
final class TableReader
{
    public function __construct(
        private readonly ParagraphReader $paragraphs,
        private readonly Findings $findings,
    ) {}

    /** Null for a row deleted with tracked changes. */
    public function row(\DOMElement $row): ?RawRow
    {
        if ($this->isDeleted($row)) {
            return null;
        }

        $properties = Xml::child($row, 'trPr');
        $before = (int) Xml::childValue($properties, 'gridBefore');
        $cells = $before > 0 ? [new RawCell('', $before)] : [];

        foreach (Xml::content($row) as $cell) {
            if ($cell->localName !== 'tc') {
                continue;
            }

            $settings = Xml::child($cell, 'tcPr');
            $merge = Xml::child($settings, 'vMerge');
            $cells[] = new RawCell(
                implode('<br>', $this->lines($cell)),
                max(1, (int) Xml::childValue($settings, 'gridSpan')),
                $merge === null ? null : Xml::value($merge) === 'restart',
            );
        }

        return RawRow::of($cells, Xml::toggle($properties, 'tblHeader') === true);
    }

    /**
     * @param non-empty-list<RawRow> $rows
     */
    public static function build(array $rows): Table
    {
        /** @var array<int, string> $open Places of the cells still growing down, by grid column. */
        $open = [];
        $heights = [];

        foreach ($rows as $index => $row) {
            $column = 0;

            foreach ($row->cells() as $place => $cell) {
                if ($cell->merge === false && isset($open[$column])) {
                    $heights[$open[$column]]++;
                } else {
                    unset($open[$column]);

                    if ($cell->merge !== null) {
                        $open[$column] = "$index:$place";
                        $heights["$index:$place"] = 1;
                    }
                }

                $column += $cell->columns;
            }
        }

        $result = [];
        $isHeader = true;

        foreach ($rows as $index => $row) {
            // Header rows only count at the top of a table.
            $isHeader = $isHeader && $row->isHeader;
            $cells = [];

            foreach ($row->cells() as $place => $cell) {
                // The rest went into the height of the cell above.
                if ($cell->merge === null || isset($heights["$index:$place"])) {
                    $cells[] = new TableCell($cell->html, $cell->columns, $heights["$index:$place"] ?? 1);
                }
            }

            $result[] = TableRow::of($cells, $isHeader);
        }

        return new Table($result);
    }

    /**
     * @return list<string>
     */
    private function lines(\DOMElement $cell): array
    {
        $lines = [];

        foreach (Xml::content($cell) as $child) {
            if ($child->localName === 'tbl') {
                array_push($lines, ...$this->flatten($child));
            } elseif ($child->localName === 'bookmarkStart') {
                $this->paragraphs->keepBookmark(Xml::value($child, 'name'));
            } elseif ($child->localName === 'p') {
                $content = $this->paragraphs->read($child);
                $label = $content->position === null ? '' : ($content->position->label ?: "\u{2022}") . ' ';

                if ($content->html !== '') {
                    $lines[] = Html::text($label) . $content->html;
                }

                foreach ($content->floating as $item) {
                    if ($item instanceof Image) {
                        $lines[] = $this->findings->inlineImage($item);
                    } else {
                        array_push($lines, ...$this->lines($item));
                    }
                }
            }
        }

        return $lines;
    }

    /**
     * A page cannot keep a table inside a table, its text stays line by line.
     *
     * @return list<string>
     */
    private function flatten(\DOMElement $table): array
    {
        $lines = [];

        foreach (Xml::content($table) as $element) {
            $row = $element->localName === 'tr' ? $this->row($element) : null;
            $cells = array_filter(array_map(static fn(RawCell $cell): string => $cell->html, $row?->cells() ?? []), static fn(string $html): bool => $html !== '');

            if ($cells !== []) {
                $lines[] = implode(' | ', $cells);
            }
        }

        $this->findings->lose(LossKind::NestedTable, Marker::plain($lines[0] ?? ''));

        return $lines;
    }

    private function isDeleted(\DOMElement $row): bool
    {
        if (Xml::child(Xml::child($row, 'trPr'), 'del') === null) {
            return false;
        }

        $this->findings->lose(LossKind::DeletedText, $row->textContent);

        return true;
    }
}
