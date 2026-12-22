<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/**
 * Goes through a part piece by piece: a paragraph or a row of a table at a
 * time. A whole table of a price list takes hundreds of megabytes, its rows
 * take almost nothing, and the walk can go on from any piece later.
 */
final class PartWalker
{
    private const WRAPPERS = ['tbl', 'sdt', 'sdtContent', 'customXml', 'ins', 'moveTo'];

    /**
     * @param int $from Number of the last piece that is done already.
     *
     * @return \Generator<int, \DOMElement|null> Pieces by their number, null at the end of a table.
     *
     * @throws DocumentError
     */
    public static function walk(\XMLReader $reader, string $part, string $root, int $from = 0): \Generator
    {
        // A file without notes may still have an empty list of them.
        if (! self::find($reader, $part, $root)) {
            return;
        }

        // Pieces live only as long as the document they are copied into.
        $owner = new \DOMDocument();
        $depth = $reader->depth;
        $number = 0;
        $isTable = false;
        $isContents = false;
        $more = self::move($reader, 'read');

        while ($more && $reader->depth > $depth) {
            $name = $reader->localName;

            if ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($name === 'tbl') {
                    $isTable = false;

                    if (++$number > $from) {
                        yield $number => null;
                    }
                }

                $more = self::move($reader, 'read');

                continue;
            }

            if ($reader->nodeType !== \XMLReader::ELEMENT) {
                $more = self::move($reader, 'next');

                continue;
            }

            $isWrapper = in_array($name, self::WRAPPERS, true);

            // Contents with page numbers: the tree of pages replaces it.
            if ($name === 'sdt') {
                $isContents = false;
            } elseif ($name === 'sdtPr') {
                // In a variable: a child does not keep its parent alive.
                $properties = self::expand($reader, $owner, $part);
                $isContents = Xml::childValue(Xml::child($properties, 'docPartObj'), 'docPartGallery') === 'Table of Contents';
            } elseif (! $isWrapper && (! $isTable || $name === 'tr') && ++$number > $from) {
                yield $number => self::expand($reader, $owner, $part);
            }

            $isInside = $isWrapper && ! $reader->isEmptyElement && ! ($name === 'sdtContent' && $isContents);
            $isTable = $isTable || ($isInside && $name === 'tbl');
            $more = self::move($reader, $isInside ? 'read' : 'next');
        }

        // The reader stops quietly at the first error, for example in a cut off file.
        if (! $more) {
            DocumentError::raise(DocumentIssue::Broken, $part);
        }

        $reader->close();
    }

    /**
     * Stops at the root, false when there is nothing inside.
     *
     * @throws DocumentError
     */
    private static function find(\XMLReader $reader, string $part, string $root): bool
    {
        do {
            if (! self::move($reader, 'read')) {
                DocumentError::raise(DocumentIssue::Broken, $part);
            }

            if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                DocumentError::raise(DocumentIssue::Forbidden, $part);
            }
        } while ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== $root);

        return ! $reader->isEmptyElement;
    }

    private static function move(\XMLReader $reader, string $method): bool
    {
        return Package::quietly(static fn(): bool => $method === 'next' ? $reader->next() : $reader->read());
    }

    /**
     * @throws DocumentError
     */
    private static function expand(\XMLReader $reader, \DOMDocument $owner, string $part): \DOMElement
    {
        $node = null;
        Package::quietly(static function () use ($reader, $owner, &$node): bool {
            $node = $reader->expand($owner);

            return $node !== false;
        });

        return $node instanceof \DOMElement ? $node : DocumentError::raise(DocumentIssue::Broken, $part);
    }
}
