<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\Section;
use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\Heading;
use Fluko\DocImport\Domain\Document\Loss;
use Fluko\DocImport\Domain\Docx\Package;

defined('ABSPATH') || exit;

/** An uploaded file read with the chosen options. */
final class Source
{
    /**
     * @param int                     $level     The level it was split by.
     * @param int                     $boldLines Lines that could be headings.
     * @param non-empty-list<Section> $sections
     */
    public function __construct(
        public readonly Package $package,
        public readonly Document $document,
        public readonly int $level,
        public readonly int $boldLines,
        public readonly array $sections,
    ) {}

    /** Automatic numbers exist, so it makes sense to ask about them. */
    public function hasNumbers(): bool
    {
        foreach ($this->sections as $section) {
            if ($section->number !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Losses with the position of the page they happened on.
     *
     * @return list<array{kind: string, section: string, sample: string, position: int}>
     */
    public function losses(): array
    {
        $places = [];

        foreach ($this->sections as $section) {
            foreach ([$section->title, ...array_map(static fn(Block $block): string => $block instanceof Heading ? $block->text() : '', $section->blocks)] as $name) {
                $places[$name] ??= $section->position;
            }
        }

        return array_map(static fn(Loss $loss): array => [
            'kind' => $loss->kind->value,
            'section' => $loss->section,
            'sample' => $loss->sample,
            'position' => $loss->section === '' ? 0 : $places[$loss->section] ?? -1,
        ], $this->document->losses);
    }
}
