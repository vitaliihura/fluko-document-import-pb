<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\MarkerKind;

defined('ABSPATH') || exit;

/** Finds the page and the anchor for every bookmark that is linked to. */
final class Targets
{
    /** @var array<string, Target> */
    private array $found = [];

    /** @var array<string, true> */
    private readonly array $linked;

    /**
     * @param list<string> $linked
     */
    public function __construct(array $linked)
    {
        $this->linked = array_fill_keys($linked, true);
    }

    /**
     * @param list<string> $bookmarks
     */
    public function page(int $position, array $bookmarks): void
    {
        foreach ($bookmarks as $bookmark) {
            $this->found[$bookmark] ??= new Target($position);
        }
    }

    /**
     * Anchor for a block, empty when nothing links to it. A block has one id,
     * so all bookmarks inside it share the first one.
     */
    public function anchor(int $position, string $html): string
    {
        $anchor = '';

        foreach (Marker::values($html, MarkerKind::Bookmark) as $bookmark) {
            if (! isset($this->linked[$bookmark]) || isset($this->found[$bookmark])) {
                continue;
            }

            $anchor = $anchor === '' ? self::name($bookmark) : $anchor;
            $this->found[$bookmark] = new Target($position, $anchor);
        }

        return $anchor;
    }

    public function of(string $bookmark): ?Target
    {
        return $this->found[$bookmark] ?? null;
    }

    /** Word allows letters of any language in a name, an address does not. */
    private static function name(string $bookmark): string
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $bookmark) === 1
            ? 'doc-' . ltrim($bookmark, '_')
            : 'doc-' . substr(md5($bookmark), 0, 10);
    }
}
