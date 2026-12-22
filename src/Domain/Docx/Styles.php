<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/**
 * Paragraph and character styles with their inheritance. Built-in styles keep
 * English names in every language of Word, only their identifiers differ.
 */
final class Styles
{
    /**
     * @param array<string, array{name: string, base: string, outline: ?int, numbering: ?\DOMElement, run: ?\DOMElement}> $items
     */
    private function __construct(private readonly array $items) {}

    public static function fromXml(?\DOMElement $xml): self
    {
        $items = [];

        foreach ($xml === null ? [] : Xml::children($xml) as $style) {
            if ($style->localName !== 'style') {
                continue;
            }

            $paragraph = Xml::child($style, 'pPr');
            $outline = Xml::childValue($paragraph, 'outlineLvl');
            $items[Xml::value($style, 'styleId')] = [
                'name' => strtolower(Xml::childValue($style, 'name')),
                'base' => Xml::childValue($style, 'basedOn'),
                'outline' => $outline === '' ? null : (int) $outline,
                'numbering' => Xml::child($paragraph, 'numPr'),
                'run' => Xml::child($style, 'rPr'),
            ];
        }

        return new self($items);
    }

    /** Heading level from 1 to 9, 0 for ordinary text. */
    public function headingLevel(string $id): int
    {
        foreach ($this->chain($id) as $style) {
            if (preg_match('/^heading ([1-9])$/', $style['name'], $match) === 1) {
                return (int) $match[1];
            }

            // Level 9 is Word's way to say "body text", also over a heading
            // style: the title of the contents is built like that.
            if ($style['outline'] !== null) {
                return $style['outline'] < 9 ? $style['outline'] + 1 : 0;
            }
        }

        return 0;
    }

    /** Whether the style or one it is based on has a name that fits. */
    public function matches(string $id, string $pattern): bool
    {
        foreach ($this->chain($id) as $style) {
            if (preg_match($pattern, $style['name']) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The w:numPr element a paragraph gets from its style. */
    public function numbering(string $id): ?\DOMElement
    {
        foreach ($this->chain($id) as $style) {
            if ($style['numbering'] !== null) {
                return $style['numbering'];
            }
        }

        return null;
    }

    public function toggle(string $id, string $property): ?bool
    {
        foreach ($this->chain($id) as $style) {
            $value = Xml::toggle($style['run'], $property);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    public function verticalAlign(string $id): string
    {
        foreach ($this->chain($id) as $style) {
            $value = Xml::childValue($style['run'], 'vertAlign');

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @return \Generator<string, array{name: string, base: string, outline: ?int, numbering: ?\DOMElement, run: ?\DOMElement}>
     */
    private function chain(string $id): \Generator
    {
        $seen = [];

        while (isset($this->items[$id]) && ! isset($seen[$id])) {
            $seen[$id] = true;

            yield $id => $this->items[$id];

            $id = $this->items[$id]['base'];
        }
    }
}
