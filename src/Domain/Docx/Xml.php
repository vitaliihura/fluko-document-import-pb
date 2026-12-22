<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Names and short lookups for WordprocessingML nodes. */
final class Xml
{
    public const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    public const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    public const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    public const WP = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    public const V = 'urn:schemas-microsoft-com:vml';

    public static function child(?\DOMNode $parent, string $name): ?\DOMElement
    {
        foreach ($parent === null ? [] : self::children($parent) as $child) {
            if ($child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return list<\DOMElement>
     */
    public static function children(\DOMNode $parent): array
    {
        $children = [];

        for ($node = $parent->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof \DOMElement) {
                $children[] = $node;
            }
        }

        return $children;
    }

    /**
     * @return list<\DOMElement>
     */
    public static function descendants(\DOMElement $parent, string $namespace, string $name): array
    {
        $found = [];

        foreach ($parent->getElementsByTagNameNS($namespace, $name) as $element) {
            $found[] = $element;
        }

        return $found;
    }

    /** Value of a w: attribute, w:val by default. */
    public static function value(?\DOMElement $element, string $attribute = 'val'): string
    {
        return $element === null ? '' : $element->getAttributeNS(self::W, $attribute);
    }

    public static function childValue(?\DOMNode $parent, string $name): string
    {
        return self::value(self::child($parent, $name));
    }

    /** On, off or not mentioned: `<w:b/>` turns bold on, `<w:b w:val="0"/>` turns it off. */
    public static function toggle(?\DOMNode $properties, string $name): ?bool
    {
        $element = self::child($properties, $name);

        return $element === null ? null : ! in_array(self::value($element), ['0', 'false', 'off', 'none'], true);
    }

    /**
     * Children with the wrappers opened: content controls, custom XML and
     * accepted insertions only surround the content.
     *
     * @return list<\DOMElement>
     */
    public static function content(\DOMNode $parent): array
    {
        $content = [];

        foreach (self::children($parent) as $child) {
            $inside = match ($child->localName) {
                'sdt' => self::child($child, 'sdtContent'),
                'customXml', 'ins', 'moveTo' => $child,
                default => false,
            };

            if ($inside === false) {
                $content[] = $child;
            } elseif ($inside !== null) {
                array_push($content, ...self::content($inside));
            }
        }

        return $content;
    }
}
