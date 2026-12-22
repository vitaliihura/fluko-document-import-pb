<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** Collects what is only clear once the whole document is read. */
final class Findings
{
    private const SAMPLE_LENGTH = 120;

    /** @var list<Loss> */
    private array $losses = [];

    /** @var array<string, Loss> */
    private array $links = [];

    /** @var array<string, true> */
    private array $bookmarks = [];

    /** @var array<string, true> */
    private array $notes = [];

    /** @var list<Image> */
    private array $inlineImages = [];

    private string $section = '';

    public function enterSection(string $title): void
    {
        $this->section = $title;
    }

    /** Notes the loss and returns a marker when the place must stay visible. */
    public function lose(LossKind $kind, string $sample = ''): string
    {
        $this->losses[] = new Loss($kind, $this->section, self::sample($sample));

        return $kind->leavesGap() ? Marker::make(MarkerKind::Gap, $kind->value) : '';
    }

    public function bookmark(string $name): string
    {
        // Word puts _GoBack at the last edited place of every file.
        if ($name === '' || $name === '_GoBack') {
            return '';
        }

        $this->bookmarks[$name] = true;

        return Marker::make(MarkerKind::Bookmark, $name);
    }

    public function link(string $bookmark, string $html): string
    {
        $this->links[$bookmark] ??= new Loss(LossKind::DeadLink, $this->section, self::sample(Marker::plain($html)));

        return Marker::make(MarkerKind::Link, $bookmark);
    }

    public function note(string $id): string
    {
        $this->notes[$id] = true;

        return Marker::make(MarkerKind::Note, $id);
    }

    public function hasNote(string $id): bool
    {
        return isset($this->notes[$id]);
    }

    public function inlineImage(Image $image): string
    {
        $this->inlineImages[] = $image;

        return Marker::make(MarkerKind::Image, (string) (count($this->inlineImages) - 1));
    }

    /**
     * @return list<Image>
     */
    public function inlineImages(): array
    {
        return $this->inlineImages;
    }

    /**
     * @return list<Loss>
     */
    public function losses(): array
    {
        return [...$this->losses, ...array_values(array_diff_key($this->links, $this->bookmarks))];
    }

    /**
     * @return list<string>
     */
    public function linkTargets(): array
    {
        return array_map(strval(...), array_keys(array_intersect_key($this->links, $this->bookmarks)));
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return [
            'section' => $this->section,
            'losses' => array_map(DocumentCodec::loss(...), $this->losses),
            'links' => array_map(DocumentCodec::loss(...), $this->links),
            'bookmarks' => array_map(strval(...), array_keys($this->bookmarks)),
            'notes' => array_map(strval(...), array_keys($this->notes)),
            'images' => array_map(DocumentCodec::block(...), $this->inlineImages),
        ];
    }

    /**
     * @param array<array-key, mixed> $state
     */
    public function restore(array $state): void
    {
        $this->section = is_string($state['section'] ?? null) ? $state['section'] : '';
        $this->losses = DocumentCodec::losses($state['losses'] ?? null);
        $this->bookmarks = array_fill_keys(DocumentCodec::strings($state['bookmarks'] ?? null), true);
        $this->notes = array_fill_keys(DocumentCodec::strings($state['notes'] ?? null), true);
        $this->inlineImages = DocumentCodec::images($state['images'] ?? null);

        foreach (is_array($state['links'] ?? null) ? $state['links'] : [] as $bookmark => $link) {
            $this->links[$bookmark] = DocumentCodec::toLoss($link);
        }
    }

    private static function sample(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::SAMPLE_LENGTH ? mb_substr($text, 0, self::SAMPLE_LENGTH - 3) . '...' : $text;
    }
}
