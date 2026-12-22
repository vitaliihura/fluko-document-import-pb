<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Builder;

defined('ABSPATH') || exit;

/** A plugin that keeps the page in its own format next to the text of WordPress. */
final class PageBuilder
{
    /**
     * @param non-empty-list<string>       $meta    Post meta with the page in the format of the builder. The first one is the page itself, the others go into copies only.
     * @param \Closure(int, string): void  $save    Gets the page and its blocks, throws when the page cannot be saved.
     * @param \Closure(int): void          $refresh Clears what the builder has cached for a page.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $meta,
        public readonly \Closure $save,
        public readonly \Closure $refresh,
        public readonly bool $isActive = true,
    ) {}
}
