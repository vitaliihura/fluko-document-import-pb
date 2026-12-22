<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** Where a bookmark ended up. */
final class Target
{
    /**
     * @param string $anchor Empty for the top of the page.
     */
    public function __construct(
        public readonly int $position,
        public readonly string $anchor = '',
    ) {}
}
