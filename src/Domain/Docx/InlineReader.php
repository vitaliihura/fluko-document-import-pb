<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Document\Marker;

defined('ABSPATH') || exit;

/**
 * Text inside one paragraph: formatting, links, fields, notes, pictures.
 *
 * One instance reads a whole part, because a field may open in one paragraph
 * and close in another.
 */
final class InlineReader
{
    /** @var list<InlineFrame> */
    private array $frames = [];

    private string $html = '';

    /** Bookmarks waiting for the next visible text. */
    private string $bookmarks = '';

    /** @var list<Image|\DOMElement> */
    private array $floating = [];

    public function __construct(
        private readonly Styles $styles,
        private readonly Relationships $relationships,
        private readonly DrawingReader $drawings,
        private readonly Findings $findings,
    ) {}

    /** Empty when there is nothing to see in the paragraph. */
    public function read(\DOMElement $paragraph): string
    {
        $this->html = '';
        $this->floating = [];
        $this->walk($paragraph);
        $html = trim(self::join($this->finish()));

        if (! Marker::isVisible($html)) {
            $this->bookmarks .= Marker::bookmarksOf($html);

            return '';
        }

        $html = $this->bookmarks . $html;
        $this->bookmarks = '';

        return $html;
    }

    /**
     * Pictures and text boxes of the last paragraph.
     *
     * @return list<Image|\DOMElement>
     */
    public function floating(): array
    {
        return $this->floating;
    }

    /** A bookmark between paragraphs belongs to the text after it. */
    public function keepBookmark(string $name): void
    {
        $this->bookmarks .= $this->findings->bookmark($name);
    }

    /** A field left open in a damaged file must not swallow the rest of it. */
    public function closeFields(): void
    {
        $this->frames = [];
    }

    /**
     * Fields that are still open and bookmarks that wait for text.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return [
            'bookmarks' => $this->bookmarks,
            'frames' => array_map(static fn(InlineFrame $frame): array => get_object_vars($frame), $this->frames),
        ];
    }

    /**
     * @param array<array-key, mixed> $state
     */
    public function restore(array $state): void
    {
        $this->bookmarks = is_string($state['bookmarks'] ?? null) ? $state['bookmarks'] : '';

        foreach (is_array($state['frames'] ?? null) ? $state['frames'] : [] as $saved) {
            if (! is_array($saved)) {
                continue;
            }

            $this->frames[] = $frame = new InlineFrame(($saved['isField'] ?? null) === true);
            $frame->instruction = is_string($saved['instruction'] ?? null) ? $saved['instruction'] : '';
            $frame->html = is_string($saved['html'] ?? null) ? $saved['html'] : '';
            $frame->showsResult = ($saved['showsResult'] ?? null) === true;
            $frame->isSkipped = ($saved['isSkipped'] ?? null) === true;
        }
    }

    private function walk(\DOMElement $parent): void
    {
        foreach (Xml::children($parent) as $child) {
            match ($child->localName) {
                'r' => $this->run($child),
                'hyperlink' => $this->hyperlink($child),
                'fldSimple' => $this->simpleField($child),
                'ins', 'moveTo', 'smartTag', 'customXml', 'dir', 'bdo' => $this->walk($child),
                'sdt' => $this->control($child),
                'del', 'moveFrom' => $this->deleted($child),
                'bookmarkStart' => $this->append($this->isSkipping() ? '' : $this->findings->bookmark(Xml::value($child, 'name'))),
                'oMath', 'oMathPara' => $this->append($this->isSkipping() ? '' : $this->findings->lose(LossKind::Formula, $child->textContent)),
                'AlternateContent' => $this->walk(self::choice($child)),
                default => null,
            };
        }
    }

    private function run(\DOMElement $run): void
    {
        $properties = Xml::child($run, 'rPr');
        $style = Xml::childValue($properties, 'rStyle');
        $isHidden = (Xml::toggle($properties, 'vanish') ?? $this->styles->toggle($style, 'vanish')) === true;
        $text = '';
        $hidden = '';

        foreach (Xml::children($run) as $child) {
            if ($child->localName === 'fldChar') {
                $this->append($this->format($text, $properties, $style));
                $text = '';
                $this->field(Xml::value($child, 'fldCharType'));
            } elseif ($child->localName === 'instrText') {
                $this->instruct($child->textContent);
            } elseif ($this->isSkipping()) {
                continue;
            } elseif ($isHidden) {
                $hidden .= $child->localName === 't' ? $child->textContent : '';
            } else {
                $text .= $this->piece($child);
            }
        }

        if (trim($hidden) !== '') {
            $this->findings->lose(LossKind::HiddenText, $hidden);
        }

        $this->append($this->format($text, $properties, $style));
    }

    private function piece(\DOMElement $element): string
    {
        return match ($element->localName) {
            't' => Html::text(Marker::clean($element->textContent)),
            'tab' => ' ',
            'noBreakHyphen' => '-',
            'br' => in_array(Xml::value($element, 'type'), ['page', 'column'], true) ? '' : '<br>',
            'cr' => '<br>',
            'sym' => $this->symbol($element),
            'footnoteReference' => $this->findings->note('footnote:' . Xml::value($element, 'id')),
            'endnoteReference' => $this->findings->note('endnote:' . Xml::value($element, 'id')),
            'commentReference' => $this->findings->lose(LossKind::Comment),
            'object' => $this->drawings->object($element),
            'drawing', 'pict' => $this->drawing($element),
            'ruby' => $this->ruby($element),
            'AlternateContent' => implode('', array_map($this->piece(...), Xml::children(self::choice($element)))),
            default => '',
        };
    }

    private function format(string $text, ?\DOMElement $properties, string $style): string
    {
        if ($text === '' || $properties === null || ! Marker::isVisible($text)) {
            return $text;
        }

        $isOn = fn(string $name): bool => (Xml::toggle($properties, $name) ?? $this->styles->toggle($style, $name)) === true;
        $align = Xml::childValue($properties, 'vertAlign') ?: $this->styles->verticalAlign($style);

        // A note number is raised on its own.
        if (Marker::plain($text) !== '') {
            $text = match ($align) {
                'superscript' => "<sup>$text</sup>",
                'subscript' => "<sub>$text</sub>",
                default => $text,
            };
        }

        if ($this->styles->matches($style, '/^(html code|verbatim char|source text)$/')) {
            $text = "<code>$text</code>";
        }

        if ($isOn('strike') || $isOn('dstrike')) {
            $text = "<s>$text</s>";
        }

        if ($isOn('i')) {
            $text = "<em>$text</em>";
        }

        return $isOn('b') ? "<strong>$text</strong>" : $text;
    }

    private function hyperlink(\DOMElement $element): void
    {
        $this->frames[] = $frame = new InlineFrame(false);
        $this->walk($element);

        // A field opened inside the link and never closed ends with the link.
        while (($last = array_pop($this->frames)) !== null && $last !== $frame) {
            $frame->html .= $last->html;
        }

        $id = $element->getAttributeNS(Xml::R, 'id');
        $this->append($this->link(
            $frame->html,
            $id === '' ? '' : (string) $this->relationships->address($id),
            Xml::value($element, 'anchor'),
        ));
    }

    private function simpleField(\DOMElement $element): void
    {
        $this->field('begin');
        $this->instruct(Xml::value($element, 'instr'));
        $this->field('separate');
        $this->walk($element);
        $this->field('end');
    }

    private function field(string $type): void
    {
        if ($type === 'begin') {
            $this->frames[] = new InlineFrame(true);

            return;
        }

        $frame = end($this->frames);

        if ($frame === false || ! $frame->isField) {
            return;
        }

        $code = FieldCode::parse($frame->instruction);

        if ($type === 'separate') {
            $frame->showsResult = true;
            $frame->isSkipped = $code->isGeneratedList();

            if ($code->name === 'INDEX') {
                $this->findings->lose(LossKind::Index);
            }

            return;
        }

        if ($type === 'end') {
            array_pop($this->frames);

            // Old formulas typed as a field, `EQ \f(1;2)`, have no result.
            $this->append($code->name === 'EQ' && ! $this->isSkipping()
                ? $this->findings->lose(LossKind::Formula, $frame->instruction)
                : $this->link($frame->html, $code->address(), $code->bookmark()));
        }
    }

    private function instruct(string $text): void
    {
        $frame = end($this->frames);

        if ($frame !== false && $frame->isField && ! $frame->showsResult) {
            $frame->instruction .= $text;
        }
    }

    private function isSkipping(): bool
    {
        foreach ($this->frames as $frame) {
            if (! $frame->showsResult || $frame->isSkipped) {
                return true;
            }
        }

        return false;
    }

    private function append(string $html): void
    {
        $frame = end($this->frames);

        if ($frame === false) {
            $this->html .= $html;
        } else {
            $frame->html .= $html;
        }
    }

    /** Closes the paragraph and keeps fields that go on in the next one. */
    private function finish(): string
    {
        $html = '';

        foreach (array_reverse($this->frames) as $frame) {
            $code = FieldCode::parse($frame->instruction);
            $html = $frame->isSkipped || ! $frame->showsResult ? '' : $this->link($frame->html . $html, $code->address(), $code->bookmark());
            $frame->html = '';
        }

        return $this->html . $html;
    }

    private function link(string $html, string $address, string $bookmark): string
    {
        // A page cannot hold a link inside a link.
        if (($address === '' && $bookmark === '') || str_contains($html, '<a ') || ! Marker::isVisible($html)) {
            return $html;
        }

        if ($address === '' || str_starts_with($address, '#')) {
            return '<a href="' . $this->findings->link(ltrim($address, '#') ?: $bookmark, $html) . '">' . $html . '</a>';
        }

        if (! Html::isPublic($address)) {
            $this->findings->lose(LossKind::LocalLink, Marker::plain($html) . ' (' . $address . ')');

            return $html;
        }

        return '<a href="' . Html::attribute($address . ($bookmark === '' ? '' : '#' . $bookmark)) . '">' . $html . '</a>';
    }

    private function control(\DOMElement $control): void
    {
        // Prompts such as "Click here to enter text" stay too: some programs
        // mark a filled field as an empty one.
        $content = Xml::child($control, 'sdtContent');

        if ($content !== null) {
            $this->walk($content);
        }
    }

    private function deleted(\DOMElement $element): void
    {
        // Deleted paragraph marks and spaces are not worth a line in the report.
        if (trim($element->textContent) !== '') {
            $this->findings->lose(LossKind::DeletedText, $element->textContent);
        }
    }

    private function drawing(\DOMElement $element): string
    {
        [$marker, $found] = $this->drawings->read($element);
        array_push($this->floating, ...$found);

        return $marker;
    }

    private function symbol(\DOMElement $element): string
    {
        $font = Xml::value($element, 'font');
        $code = Xml::value($element, 'char');

        return SymbolFont::sign($font, $code) ?? $this->findings->lose(LossKind::Symbol, "$font $code");
    }

    /** Asian text with a reading aid above it: only the text itself stays. */
    private function ruby(\DOMElement $element): string
    {
        return Html::text(Marker::clean(Xml::child($element, 'rubyBase')->textContent ?? ''));
    }

    /** New features come with a copy for old programs, only one is read. */
    private static function choice(\DOMElement $alternatives): \DOMElement
    {
        return Xml::child($alternatives, 'Choice') ?? Xml::child($alternatives, 'Fallback') ?? $alternatives;
    }

    /** Word splits a phrase into runs at every edit, the page should not. */
    private static function join(string $html): string
    {
        do {
            $html = (string) preg_replace('~</(strong|em|s|sub|sup|code)><\1>~', '', $html, -1, $count);
        } while ($count > 0);

        return $html;
    }
}
