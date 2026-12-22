<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

final class ParagraphReader
{
    public function __construct(
        private readonly Styles $styles,
        private readonly Numbering $numbering,
        private readonly InlineReader $inline,
    ) {}

    public function read(\DOMElement $paragraph): ParagraphContent
    {
        $properties = Xml::child($paragraph, 'pPr');
        $style = Xml::childValue($properties, 'pStyle');
        $level = $this->headingLevel($properties, $style);

        if ($level > 0) {
            $this->inline->closeFields();
        }

        return new ParagraphContent(
            $this->inline->read($paragraph),
            $style,
            $level,
            // Counted for an empty paragraph too: Word prints its number.
            $this->numbering->next(Xml::child($properties, 'numPr'), $this->styles->numbering($style), $style),
            $this->inline->floating(),
        );
    }

    public function keepBookmark(string $name): void
    {
        $this->inline->keepBookmark($name);
    }

    private function headingLevel(?\DOMElement $properties, string $style): int
    {
        $direct = Xml::childValue($properties, 'outlineLvl');

        if ($direct !== '') {
            return (int) $direct < 9 ? (int) $direct + 1 : 0;
        }

        return $this->styles->headingLevel($style);
    }
}
