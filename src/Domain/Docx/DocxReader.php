<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Caption;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\DocumentReader;
use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\Paragraph;
use Fluko\DocImport\Domain\Document\ParagraphKind;

defined('ABSPATH') || exit;

/** Reads a .docx file. Knows nothing about pages and WordPress. A piece is a paragraph or a row. */
final class DocxReader implements DocumentReader
{
    /** @var list<Block> */
    private array $blocks = [];
    /** Parts that are read to the end. */
    private int $parts = 0;
    /** The last finished piece of the current part. */
    private int $piece = 0;
    private int $paragraphs = 0;
    private string $title = '';

    /**
     * @param non-empty-list<array{part: string, root: string}> $sources The text, then the notes.
     */
    private function __construct(
        private readonly Package $package,
        private readonly array $sources,
        private readonly Styles $styles,
        private readonly Numbering $numbering,
        private readonly InlineReader $inline,
        private readonly ParagraphReader $reader,
        private readonly TableReader $tables,
        private readonly Findings $findings,
        private int $total,
    ) {}

    /**
     * @param array<array-key, mixed> $state Of a reader that stopped halfway.
     *
     * @throws DocumentError
     */
    public static function open(Package $package, array $state = []): self
    {
        $main = $package->mainPart();
        $relationships = $package->relationships($main);
        $findings = new Findings();
        $styles = Styles::fromXml(self::partOfType($package, $relationships, 'styles'));
        $numbering = Numbering::fromXml(self::partOfType($package, $relationships, 'numbering'), $styles);
        $inline = new InlineReader($styles, $relationships, new DrawingReader($package, $relationships, $findings), $findings);
        $paragraphs = new ParagraphReader($styles, $numbering, $inline);
        $sources = [['part' => $main, 'root' => 'body']];

        foreach (['footnotes', 'endnotes'] as $type) {
            $part = $relationships->ofType($type);

            if ($part !== null && $package->has($part)) {
                $sources[] = ['part' => $part, 'root' => $type];
            }
        }

        $int = static fn(string $key): int => is_int($state[$key] ?? null) ? $state[$key] : 0;
        $array = static fn(string $key): array => is_array($state[$key] ?? null) ? $state[$key] : [];
        $reader = new self($package, $sources, $styles, $numbering, $inline, $paragraphs, new TableReader($paragraphs, $findings), $findings, $state === [] ? $package->countParagraphs($main) : $int('total'));
        $reader->parts = $int('parts');
        $reader->piece = $int('piece');
        $reader->paragraphs = $int('paragraphs');
        $reader->title = is_string($state['title'] ?? null) ? $state['title'] : '';
        $numbering->restore($array('numbering'));
        $inline->restore($array('inline'));
        $findings->restore($array('findings'));

        return $reader;
    }

    /**
     * @throws DocumentError
     */
    public static function read(Package $package): Document
    {
        $reader = self::open($package);
        $reader->advance(static fn(): bool => false);

        return $reader->document($reader->takeBlocks());
    }

    public function advance(callable $isSpent): bool
    {
        while (isset($this->sources[$this->parts])) {
            ['part' => $part, 'root' => $root] = $this->sources[$this->parts];
            $notes = $root === 'body' ? null : $this->noteReader($part);

            foreach (PartWalker::walk($this->package->reader($part), $part, $root, $this->piece) as $piece => $element) {
                if ($notes !== null) {
                    $element === null || $this->note($element, $notes);
                } elseif ($element === null) {
                    $this->blocks[] = new TableEnd();
                } else {
                    $this->element($element);
                    $this->paragraphs += $element->localName === 'p' ? 1 : $element->getElementsByTagNameNS(Xml::W, 'p')->length;
                }

                $this->piece = $piece;

                if ($isSpent()) {
                    return false;
                }
            }

            $this->parts++;
            $this->piece = 0;
        }

        return true;
    }

    public function takeBlocks(): array
    {
        $blocks = $this->blocks;
        $this->blocks = [];

        return $blocks;
    }

    public function state(): array
    {
        return [
            'parts' => $this->parts,
            'piece' => $this->piece,
            'paragraphs' => $this->paragraphs,
            'total' => $this->total,
            'title' => $this->title,
            'numbering' => $this->numbering->state(),
            'inline' => $this->inline->state(),
            'findings' => $this->findings->state(),
        ];
    }

    public function document(array $blocks): Document
    {
        $notes = [];
        $text = [];

        foreach ($blocks as $block) {
            if ($block instanceof Note) {
                $notes[$block->id] = $block->html;
            } else {
                $text[] = $block;
            }
        }

        return new Document($this->title, BlockFinisher::finish($text), $notes, $this->findings->inlineImages(), $this->findings->losses(), $this->findings->linkTargets());
    }

    private function element(\DOMElement $element): void
    {
        match ($element->localName) {
            'p' => $this->paragraph($element),
            'tr' => $this->row($element),
            'tbl' => $this->table($element),
            'sdt' => $this->elements(Xml::child($element, 'sdtContent')),
            'customXml', 'ins', 'moveTo', 'txbxContent', 'sdtContent', 'Choice' => $this->elements($element),
            'AlternateContent' => $this->elements(Xml::child($element, 'Choice') ?? $element),
            'bookmarkStart' => $this->reader->keepBookmark(Xml::value($element, 'name')),
            'altChunk' => $this->findings->lose(LossKind::EmbeddedObject),
            default => null,
        };
    }

    private function elements(?\DOMElement $parent): void
    {
        foreach ($parent === null ? [] : Xml::children($parent) as $child) {
            $this->element($child);
        }
    }

    private function row(\DOMElement $element): void
    {
        $row = $this->tables->row($element);

        if ($row !== null) {
            $this->blocks[] = $row;
        }
    }

    /** Only a table inside a text box comes as a whole. */
    private function table(\DOMElement $element): void
    {
        foreach (Xml::content($element) as $child) {
            $child->localName === 'tr' && $this->row($child);
        }

        $this->blocks[] = new TableEnd();
    }

    private function paragraph(\DOMElement $element): void
    {
        $content = $this->reader->read($element);

        if ($this->styles->matches($content->style, '/^(toc \d|toc heading|table of figures|index \d)$/')) {
            return;
        }

        if ($content->html !== '') {
            $this->text($content);
        }

        foreach ($content->floating as $item) {
            if ($item instanceof Image) {
                $this->blocks[] = $item;
            } else {
                $this->element($item);
            }
        }
    }

    private function text(ParagraphContent $content): void
    {
        $plain = Marker::plain($content->html);

        if ($content->headingLevel > 0 && $plain !== '') {
            $this->findings->enterSection($plain);
            $this->blocks[] = new Heading($content->headingLevel, $content->html, $content->position->label ?? '');

            return;
        }

        if ($this->title === '' && $plain !== '' && $this->styles->matches($content->style, '/^title$/')) {
            $this->title = $plain;

            return;
        }

        $this->blocks[] = match (true) {
            $this->styles->matches($content->style, '/^caption$/') => new Caption($content->html),
            $content->position !== null => new NumberedParagraph($content->position, $content->html),
            default => $this->plainParagraph($content),
        };
    }

    private function plainParagraph(ParagraphContent $content): Paragraph
    {
        $kind = $this->kind($content->style);

        // The whole block is code already.
        return new Paragraph($kind === ParagraphKind::Code ? str_replace(['<code>', '</code>'], '', $content->html) : $content->html, $kind);
    }

    private function kind(string $style): ParagraphKind
    {
        return match (true) {
            $this->styles->matches($style, '/^(intense quote|quote|block text|quotations)$/') => ParagraphKind::Quote,
            $this->styles->matches($style, '/^(html preformatted|preformatted text|source code)$/') => ParagraphKind::Code,
            default => ParagraphKind::Text,
        };
    }

    /** Notes have their own links and pictures, so they get their own reader. */
    private function noteReader(string $part): InlineReader
    {
        $relationships = $this->package->relationships($part);

        return new InlineReader($this->styles, $relationships, new DrawingReader($this->package, $relationships, $this->findings), $this->findings);
    }

    private function note(\DOMElement $note, InlineReader $inline): void
    {
        $id = $note->localName . ':' . Xml::value($note, 'id');

        // The file also keeps separator lines and notes nobody refers to.
        if (! $this->findings->hasNote($id)) {
            return;
        }

        $lines = [];

        foreach (Xml::content($note) as $paragraph) {
            $html = $paragraph->localName === 'p' ? $inline->read($paragraph) : '';

            if ($html !== '') {
                $lines[] = $html;
            }

            foreach ($paragraph->localName === 'p' ? $inline->floating() : [] as $item) {
                if ($item instanceof Image) {
                    $lines[] = $this->findings->inlineImage($item);
                }
            }
        }

        $this->blocks[] = new Note($id, implode('<br>', $lines));
    }

    private static function partOfType(Package $package, Relationships $relationships, string $type): ?\DOMElement
    {
        $part = $relationships->ofType($type);

        return $part === null ? null : $package->xml($part);
    }
}
