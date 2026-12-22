<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Document
{
    /**
     * @param string                $title  Text in the Title style, empty when there is none.
     * @param list<Block>           $blocks
     * @param array<string, string> $notes  HTML by the value of a note marker.
     * @param list<Image>           $inlineImages Pictures inside table cells, by the value of an image marker.
     * @param list<Loss>            $losses
     * @param list<string>          $linkTargets  Bookmarks that links of the document point to.
     */
    public function __construct(
        public readonly string $title,
        public readonly array $blocks,
        public readonly array $notes,
        public readonly array $inlineImages,
        public readonly array $losses,
        public readonly array $linkTargets = [],
    ) {}

    /**
     * @param list<Block> $blocks
     */
    public function withBlocks(array $blocks): self
    {
        return new self($this->title, $blocks, $this->notes, $this->inlineImages, $this->losses, $this->linkTargets);
    }

    /**
     * @return list<Heading>
     */
    public function headings(): array
    {
        return array_values(array_filter($this->blocks, static fn(Block $block): bool => $block instanceof Heading));
    }
}
