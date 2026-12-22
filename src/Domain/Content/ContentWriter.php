<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\ListItem;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\MarkerKind;
use Fluko\DocImport\Domain\Document\Paragraph;
use Fluko\DocImport\Domain\Document\ParagraphKind;
use Fluko\DocImport\Domain\Document\Table;

defined('ABSPATH') || exit;

/** Writes the sections of a document as block markup. */
final class ContentWriter
{
    private const TEXT_LENGTH = 4000;

    private readonly Targets $targets;

    /** @var array<string, PageImage> */
    private array $images = [];

    /** @var list<PageContent> */
    private array $pages = [];

    /**
     * @param list<Section>            $sections
     * @param int                      $level       The level the document was split by.
     * @param callable(string): string $fingerprint Of a part of the package.
     */
    private function __construct(
        private readonly Document $document,
        array $sections,
        private readonly int $level,
        private readonly bool $withNumbers,
        private $fingerprint,
    ) {
        $this->targets = new Targets($document->linkTargets);
        $parents = array_fill_keys(array_map(static fn(Section $section): int => $section->parent ?? -1, $sections), true);

        foreach ($sections as $section) {
            $this->targets->page($section->position, $section->bookmarks);
            $this->pages[] = $this->page($section, isset($parents[$section->position]));
        }
    }

    /**
     * @param list<Section>            $sections
     * @param callable(string): string $fingerprint
     *
     * @return array{pages: list<PageContent>, images: list<PageImage>}
     */
    public static function write(Document $document, array $sections, int $level, bool $withNumbers, callable $fingerprint): array
    {
        $writer = new self($document, $sections, $level, $withNumbers, $fingerprint);

        return ['pages' => array_map($writer->link(...), $writer->pages), 'images' => array_values($writer->images)];
    }

    private function page(Section $section, bool $hasPages): PageContent
    {
        $markup = $this->pictures($this->blocks($section), $section->position);
        [$markup, $notes] = $this->notes($markup, $section->position);
        // A chapter with nothing but sections in it would be an empty page.
        $listsPages = $hasPages && ($section->position === 0 || ! $section->hasContent());

        return new PageContent(
            $section->position,
            $section->parent,
            $this->numbered('', $section->number),
            $section->newTitle === '' ? $section->title : $section->newTitle,
            $section->title,
            $markup,
            $notes,
            $listsPages,
            self::text($section),
            // Without titles and numbers: they are compared apart from the text.
            md5(serialize([Marker::replace($markup, static fn(MarkerKind $kind, string $value): string => $kind === MarkerKind::Number ? '' : Marker::make($kind, $value)), $notes, $listsPages])),
        );
    }

    /** Addresses of sections are known only after all of them are written. */
    private function link(PageContent $page): PageContent
    {
        $address = function (string $bookmark): ?string {
            $target = $this->targets->of($bookmark);

            return $target === null ? null : Marker::make(MarkerKind::Page, $target->position . '#' . $target->anchor);
        };

        return new PageContent(
            $page->position,
            $page->parent,
            $page->prefix,
            $page->name,
            $page->source,
            Marker::replaceLinks($page->markup, $address),
            array_map(static fn(array $note): array => ['id' => $note['id'], 'content' => Marker::replaceLinks($note['content'], $address)], $page->notes),
            $page->listsPages,
            $page->text,
            $page->hash,
        );
    }

    private function blocks(Section $section): string
    {
        $markup = [];
        $blocks = $section->blocks;

        for ($index = 0, $count = count($blocks); $index < $count; $index++) {
            $block = $blocks[$index];
            $group = [$block];

            while ($index + 1 < $count && self::belongTogether($block, $blocks[$index + 1])) {
                $group[] = $blocks[++$index];
            }

            $markup[] = $this->group($group, $section->position);
        }

        return self::withoutBookmarks(implode("\n\n", $markup));
    }

    private static function belongTogether(Block $block, Block $next): bool
    {
        return ($block instanceof ListItem && $next instanceof ListItem)
            || ($block instanceof Paragraph && $next instanceof Paragraph && $block->kind === $next->kind && $block->kind !== ParagraphKind::Text);
    }

    /**
     * @param non-empty-list<Block> $group
     */
    private function group(array $group, int $position): string
    {
        $block = $group[0];
        $anchor = fn(string $html): string => $this->targets->anchor($position, $html);

        if ($block instanceof ListItem) {
            return ListMarkup::of(
                array_values(array_filter($group, static fn(Block $item): bool => $item instanceof ListItem)),
                static fn(ListItem $item): string => $anchor($item->html),
            );
        }

        if ($block instanceof Heading) {
            $level = max(2, min(6, $block->level - $this->level + 1));

            $number = $this->numbered('', $block->number);

            return BlockMarkup::heading($level, ($number === '' ? '' : Marker::make(MarkerKind::Number, $number)) . $block->html, $anchor($block->html));
        }

        if ($block instanceof Image) {
            $key = $this->image($block, $position);

            return BlockMarkup::image(Marker::make(MarkerKind::ImageId, $key), Marker::make(MarkerKind::ImageUrl, $key), $block->alt, $block->caption, $anchor($block->caption));
        }

        if ($block instanceof Table) {
            $bookmarks = $block->caption;

            foreach ($block->rows as $row) {
                $bookmarks .= Marker::bookmarksOf($row->packed);
            }

            return BlockMarkup::table($block, $anchor($bookmarks));
        }

        $lines = array_map(static fn(Block $line): string => $line instanceof Paragraph ? $line->html : '', $group);

        return match ($block instanceof Paragraph ? $block->kind : ParagraphKind::Text) {
            ParagraphKind::Quote => BlockMarkup::quote(array_map(static fn(string $line): string => BlockMarkup::paragraph($line, $anchor($line)), $lines), ''),
            ParagraphKind::Code => BlockMarkup::code(str_replace('<br>', "\n", implode("\n", $lines)), $anchor(implode('', $lines))),
            ParagraphKind::Text => BlockMarkup::paragraph($lines[0], $anchor($lines[0])),
        };
    }

    private function numbered(string $title, string $number): string
    {
        return $this->withNumbers && $number !== '' ? $number . ' ' . $title : $title;
    }

    private function image(Image $image, int $position): string
    {
        $key = ($this->fingerprint)($image->part);
        $this->images[$key] ??= new PageImage($key, $image->part, $image->type, $image->alt, $position);

        return $key;
    }

    /** Pictures inside a line or a cell of a table. */
    private function pictures(string $html, int $position): string
    {
        return Marker::replace($html, function (MarkerKind $kind, string $value) use ($position): string {
            $image = $kind === MarkerKind::Image ? $this->document->inlineImages[(int) $value] ?? null : null;

            if ($image === null) {
                return $kind === MarkerKind::Image ? '' : Marker::make($kind, $value);
            }

            $key = $this->image($image, $position);

            return '<img class="wp-image-' . Marker::make(MarkerKind::ImageId, $key) . '" src="' . Marker::make(MarkerKind::ImageUrl, $key) . '" alt="' . Html::attribute($image->alt) . '">';
        });
    }

    /**
     * Notes in the format of the footnotes block. Ids are built from the text:
     * Word renumbers its notes, and an unchanged page must stay unchanged.
     *
     * @return array{string, list<array{id: string, content: string}>}
     */
    private function notes(string $markup, int $position): array
    {
        $notes = [];
        $used = [];
        $markup = Marker::replace($markup, function (MarkerKind $kind, string $value) use (&$notes, &$used, $position): string {
            if ($kind !== MarkerKind::Note) {
                return Marker::make($kind, $value);
            }

            if (! isset($this->document->notes[$value])) {
                return '';
            }

            if (! isset($used[$value])) {
                $content = self::withoutBookmarks($this->pictures($this->document->notes[$value], $position));
                $used[$value] = ['number' => count($used) + 1, 'times' => 0];
                $notes[$value] = ['id' => self::uuid(count($used) . $content), 'content' => $content];
            }

            $used[$value]['times']++;
            $id = $notes[$value]['id'];
            $times = $used[$value]['times'] > 1 ? '-' . $used[$value]['times'] : '';

            return '<sup data-fn="' . $id . '" class="fn"><a href="#' . $id . '" id="' . $id . '-link' . $times . '">' . $used[$value]['number'] . '</a></sup>';
        });

        return [$markup, array_values($notes)];
    }

    private static function uuid(string $seed): string
    {
        return (string) preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', md5($seed));
    }

    private static function withoutBookmarks(string $html): string
    {
        return Marker::replace($html, static fn(MarkerKind $kind, string $value): string => $kind === MarkerKind::Bookmark ? '' : Marker::make($kind, $value));
    }

    private static function text(Section $section): string
    {
        $text = '';

        foreach ($section->blocks as $block) {
            foreach (self::texts($block) as $line) {
                $text .= Marker::plain($line) . ' ';

                if (strlen($text) > self::TEXT_LENGTH * 4) {
                    break 2;
                }
            }
        }

        return trim(mb_substr($text, 0, self::TEXT_LENGTH));
    }

    /**
     * @return iterable<string>
     */
    private static function texts(Block $block): iterable
    {
        if ($block instanceof Table) {
            foreach ($block->rows as $row) {
                foreach ($row->cells() as $cell) {
                    yield $cell->html;
                }
            }
        } elseif ($block instanceof Image) {
            yield $block->caption;
        } elseif ($block instanceof Heading || $block instanceof ListItem || $block instanceof Paragraph) {
            yield $block->html;
        }
    }
}
