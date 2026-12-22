<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** What the user changed in the preview, by position of the section. */
final class TreeEdits
{
    /**
     * @param array<int, true>   $skipped Left out together with everything under them.
     * @param array<int, string> $titles
     */
    public function __construct(
        public readonly array $skipped = [],
        public readonly array $titles = [],
    ) {}
}
