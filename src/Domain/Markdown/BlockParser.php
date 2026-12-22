<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Markdown;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\ListItem;
use Fluko\DocImport\Domain\Document\ListStyle;
use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\Paragraph;
use Fluko\DocImport\Domain\Document\ParagraphKind;
use Fluko\DocImport\Domain\Document\Table;
use Fluko\DocImport\Domain\Document\TableCell;
use Fluko\DocImport\Domain\Document\TableRow;

defined('ABSPATH') || exit;

/** Headings, paragraphs, lists, tables and code of Markdown, line by line. */
final class BlockParser
{
    private const HEADING = '/^ {0,3}(#{1,6})(?:\s+(.*?))?(?:\s+#+)?\s*$/';
    private const FENCE = '/^ {0,3}(`{3,}|~{3,})(.*)$/';
    private const RULE = '/^ {0,3}([-*_])(?:\s*\1){2,}\s*$/';
    private const ITEM = '/^( {0,3})([-*+]|\d{1,9}[.)])( +|$)(.*)$/';
    private const DELIMITER = '/^ {0,3}\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/';
    private const HTML = '/^ {0,3}<(table|h[1-6])[\s>]/i';
    /** Deeper lists are a sign of a broken file. */
    private const DEEPEST = 20;

    /** @var list<Block> */
    private array $blocks = [];

    public function __construct(
        private readonly InlineParser $inline,
        private readonly Findings $findings,
        private readonly int $depth = 0,
    ) {}

    /**
     * @param list<string> $lines
     *
     * @return list<Block>
     */
    public function parse(array $lines): array
    {
        for ($at = 0, $count = count($lines); $at < $count;) {
            $line = $lines[$at];

            $at = match (true) {
                trim($line) === '' => $at + 1,
                preg_match(self::FENCE, $line, $match) === 1 => $this->fence($lines, $at, $match[1]),
                str_starts_with($line, '    ') => $this->indented($lines, $at),
                preg_match(self::HEADING, $line, $match) === 1 => $this->heading(strlen($match[1]), $match[2] ?? '', $at + 1),
                preg_match(self::RULE, $line) === 1 => $at + 1,
                trim($line) === '$$' || preg_match('/^\s*\$\$.*\$\$\s*$/', $line) === 1 => $this->formula($lines, $at),
                preg_match('/^ {0,3}>/', $line) === 1 => $this->quote($lines, $at),
                preg_match(self::ITEM, $line) === 1 => $this->list($lines, $at),
                $this->isTable($lines, $at) => $this->table($lines, $at),
                preg_match('/^ {0,3}<!--/', $line) === 1 => $this->comment($lines, $at),
                preg_match(self::HTML, $line, $match) === 1 && ($end = self::end($lines, $at, $match[1])) !== null => $this->html(strtolower($match[1]), array_slice($lines, $at, $end - $at), $end),
                default => $this->paragraph($lines, $at),
            };
        }

        return $this->blocks;
    }

    private function heading(int $level, string $text, int $next): int
    {
        $name = '';

        // The name of the place, as Pandoc and many wikis write it.
        if (preg_match('/^(.*?)\s*\{#([^\s}]+)[^}]*\}$/', $text, $match) === 1) {
            [, $text, $name] = $match;
        }

        $html = $this->inline->html($text);
        $plain = Marker::plain($html);

        if ($plain !== '') {
            $this->findings->enterSection($plain);
            $this->blocks[] = new Heading($level, $this->inline->place($plain, $name) . $html);
        } elseif ($text !== '') {
            // Only a logo: there is no name for a page in it.
            $this->paragraph([$text], 0);
        }

        return $next;
    }

    /**
     * @param list<string> $lines
     */
    private function fence(array $lines, int $at, string $fence): int
    {
        $code = [];
        $indent = strspn($lines[$at], ' ');

        for ($at++; isset($lines[$at]) && preg_match('/^ {0,3}' . $fence[0] . '{' . strlen($fence) . ',}\s*$/', $lines[$at]) !== 1; $at++) {
            $code[] = substr($lines[$at], min($indent, strspn($lines[$at], ' ')));
        }

        $this->code($code);

        return $at + 1;
    }

    /**
     * @param list<string> $lines
     */
    private function indented(array $lines, int $at): int
    {
        $code = [];

        for (; isset($lines[$at]) && (str_starts_with($lines[$at], '    ') || trim($lines[$at]) === ''); $at++) {
            $code[] = substr($lines[$at], 4);
        }

        $this->code($code);

        return $at;
    }

    /**
     * @param list<string> $code
     */
    private function code(array $code): void
    {
        $html = implode('<br>', array_map(static fn(string $line): string => Html::text(Marker::clean($line)), explode("\n", rtrim(implode("\n", $code)))));

        if ($html !== '') {
            $this->blocks[] = new Paragraph($html, ParagraphKind::Code);
        }
    }

    /**
     * @param list<string> $lines
     */
    private function formula(array $lines, int $at): int
    {
        $formula = trim($lines[$at], " \$");

        if ($formula === '') {
            for ($at++; isset($lines[$at]) && ! str_contains($lines[$at], '$$'); $at++) {
                $formula .= $lines[$at] . ' ';
            }
        }

        $this->blocks[] = new Paragraph($this->findings->lose(LossKind::Formula, $formula));

        return $at + 1;
    }

    /**
     * @param list<string> $lines
     */
    private function comment(array $lines, int $at): int
    {
        while (isset($lines[$at]) && ! str_contains($lines[$at], '-->')) {
            $at++;
        }

        $rest = isset($lines[$at]) ? trim(substr($lines[$at], (int) strpos($lines[$at], '-->') + 3)) : '';

        return $rest === '' ? $at + 1 : $this->paragraph([$rest], 0) + $at;
    }

    /**
     * Line after the closing tag, null when there is none.
     *
     * @param list<string> $lines
     */
    private static function end(array $lines, int $at, string $tag): ?int
    {
        for (; isset($lines[$at]); $at++) {
            if (stripos($lines[$at], "</$tag>") !== false) {
                return $at + 1;
            }
        }

        return null;
    }

    /**
     * Markdown has no merged cells, so tables with them are written as HTML.
     *
     * @param list<string> $lines
     */
    private function html(string $tag, array $lines, int $next): int
    {
        $text = implode("\n", $lines);

        if ($tag !== 'table') {
            return $this->heading((int) $tag[1], trim((string) preg_replace(["~^\s*<$tag\b[^>]*>|</$tag>.*$~is", '/\s+/'], ['', ' '], $text)), $next);
        }

        $rows = array_map(
            fn(array $row): TableRow => TableRow::of(
                array_map(fn(array $cell): TableCell => new TableCell($this->inline->html($cell['html']), $cell['columns'], $cell['rows']), $row['cells']),
                $row['isHeader'],
            ),
            HtmlTable::rows($text),
        );

        if ($rows !== []) {
            $this->blocks[] = new Table($rows);
        }

        return $next;
    }

    /**
     * @param list<string> $lines
     */
    private function quote(array $lines, int $at): int
    {
        $inside = [];

        // A line without the sign still belongs to the paragraph above it.
        for (; isset($lines[$at]) && trim($lines[$at]) !== '' && (preg_match('/^ {0,3}>/', $lines[$at]) === 1 || ! $this->startsBlock($lines, $at)); $at++) {
            $inside[] = (string) preg_replace('/^ {0,3}> ?/', '', $lines[$at]);
        }

        // "[!NOTE]" picks a colour on GitHub and says nothing by itself.
        if (preg_match('/^\s*\[!\w+\]\s*$/', $inside[0]) === 1) {
            array_shift($inside);
        }

        foreach ($this->depth < self::DEEPEST ? (new self($this->inline, $this->findings, $this->depth + 1))->parse($inside) : [] as $block) {
            $this->blocks[] = $block instanceof Paragraph && $block->kind === ParagraphKind::Text ? new Paragraph($block->html, ParagraphKind::Quote) : $block;
        }

        return $at;
    }

    /**
     * @param list<string> $lines
     */
    private function list(array $lines, int $at): int
    {
        $list = $this->inline->list();
        $number = null;
        $sign = '';

        while (isset($lines[$at]) && preg_match(self::ITEM, $lines[$at], $match) === 1 && preg_match(self::RULE, $lines[$at]) !== 1) {
            // Another sign starts another list.
            if ($sign !== '' && $sign !== substr($match[2], -1)) {
                break;
            }

            $sign = substr($match[2], -1);
            $isNumbered = ctype_digit($match[2][0]);
            $number = $number === null ? ($isNumbered ? (int) $match[2] : 1) : $number + 1;
            // Text further than four spaces away is code inside the item.
            $width = strlen($match[1] . $match[2]) + ($match[4] === '' || strlen($match[3]) > 4 ? 1 : strlen($match[3]));
            $inside = [substr($lines[$at], min($width, strlen($lines[$at])))];
            $wasEmpty = false;

            for ($at++; isset($lines[$at]); $at++) {
                $line = $lines[$at];
                $isEmpty = trim($line) === '';

                if (! $isEmpty && strspn($line, ' ') < $width && ($wasEmpty || preg_match(self::ITEM, $line) === 1 || $this->startsBlock($lines, $at))) {
                    // Lists written with two spaces under "1." are common too.
                    if (strspn($line, ' ') < 2 || preg_match(self::ITEM, ltrim($line)) !== 1 || strspn($line, ' ') <= strlen($match[1])) {
                        break;
                    }

                    $line = str_repeat(' ', $width) . ltrim($line);
                }

                $inside[] = substr($line, min($width, strspn($line, ' ')));
                $wasEmpty = $isEmpty;
            }

            $this->item($list, $isNumbered ? ListStyle::Decimal : ListStyle::Bullet, $number, $inside);
        }

        return $at;
    }

    /**
     * @param list<string> $lines
     */
    private function item(string $list, ListStyle $style, int $number, array $lines): void
    {
        $lines[0] = (string) preg_replace(['/^\[ \]\s/', '/^\[[xX]\]\s/'], ["\u{2610} ", "\u{2611} "], $lines[0]);
        $text = [];
        $rest = [];

        foreach ($this->depth < self::DEEPEST ? (new self($this->inline, $this->findings, $this->depth + 1))->parse($lines) : [] as $block) {
            if ($rest === [] && $block instanceof Paragraph && $block->kind === ParagraphKind::Text) {
                $text[] = $block->html;
            } else {
                $rest[] = $block;
            }
        }

        if ($text !== [] || $rest !== []) {
            $this->blocks[] = new ListItem($list, $this->depth, $style, $number, implode('<br>', $text));
        }

        // A list below joins this one, anything else stands after the item.
        foreach ($rest as $block) {
            $this->blocks[] = $block instanceof ListItem ? new ListItem($list, $block->depth, $block->style, $block->number, $block->html) : $block;
        }
    }

    /**
     * @param list<string> $lines
     */
    private function isTable(array $lines, int $at): bool
    {
        return str_contains($lines[$at], '|') && isset($lines[$at + 1])
            && preg_match(self::DELIMITER, $lines[$at + 1]) === 1
            && count(self::cells($lines[$at])) === count(self::cells($lines[$at + 1]));
    }

    /**
     * @param list<string> $lines
     */
    private function table(array $lines, int $at): int
    {
        $width = count(self::cells($lines[$at]));
        $rows = [];

        for ($index = 0; isset($lines[$at]) && trim($lines[$at]) !== '' && ($index < 2 || str_contains($lines[$at], '|') || ! $this->startsBlock($lines, $at)); $at++, $index++) {
            if ($index !== 1) {
                $cells = array_slice(array_pad(self::cells($lines[$at]), $width, ''), 0, $width);
                $rows[] = TableRow::of(array_map(fn(string $cell): TableCell => new TableCell($this->inline->html($cell)), $cells), $index === 0);
            }
        }

        // A table without names of columns: the first row is there for the syntax only.
        if (count($rows) > 1 && array_filter($rows[0]->cells(), static fn(TableCell $cell): bool => $cell->html !== '') === []) {
            array_shift($rows);
        }

        $this->blocks[] = new Table($rows);

        return $at;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $line = (string) preg_replace('/^\s*\||(?<!\\\\)\|\s*$/', '', $line);
        // A stroke inside code or after a backslash is a part of the text.
        $line = (string) preg_replace_callback('/`+[^`]*`+/', static fn(array $match): string => str_replace('|', '\\|', str_replace('\\|', '|', $match[0])), $line);

        return array_map(static fn(string $cell): string => str_replace('\\|', '|', trim($cell)), preg_split('/(?<!\\\\)\|/', $line) ?: []);
    }

    /**
     * @param list<string> $lines
     */
    private function paragraph(array $lines, int $at): int
    {
        $text = [];
        $start = $at;

        for (; isset($lines[$at]) && trim($lines[$at]) !== '' && ($at === $start || ! $this->startsBlock($lines, $at)); $at++) {
            // A line of signs under the text makes it a heading.
            if ($at > $start && preg_match('/^ {0,3}(=+|-+)\s*$/', $lines[$at], $match) === 1) {
                return $this->heading($match[1][0] === '=' ? 1 : 2, implode(' ', array_map(trim(...), $text)), $at + 1);
            }

            $text[] = ltrim($lines[$at]);
        }

        $image = $this->inline->image(trim(implode(' ', $text)));

        if ($image !== null) {
            $this->blocks[] = $image;

            return $at;
        }

        $html = $this->inline->html(implode("\n", $text));

        if (Marker::isVisible($html)) {
            $this->blocks[] = new Paragraph($html);
        } else {
            $this->inline->keep(Marker::bookmarksOf($html));
        }

        return $at;
    }

    /**
     * Whether a line ends the paragraph above it.
     *
     * @param list<string> $lines
     */
    private function startsBlock(array $lines, int $at): bool
    {
        $line = $lines[$at];

        // A number in the middle of a text is hardly ever a list.
        return preg_match(self::HEADING, $line) === 1 || preg_match(self::FENCE, $line) === 1
            || (preg_match(self::RULE, $line) === 1 && ! str_starts_with(ltrim($line), '-'))
            || preg_match('/^ {0,3}(?:>|<!--)/', $line) === 1 || preg_match(self::HTML, $line) === 1
            || preg_match($this->depth > 0 ? '/^ {0,3}(?:[-*+]|\d{1,9}[.)]) +\S/' : '/^ {0,3}(?:[-*+]|1[.)]) +\S/', $line) === 1;
    }
}
