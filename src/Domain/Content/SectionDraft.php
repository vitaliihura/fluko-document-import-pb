<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Block;

defined('ABSPATH') || exit;

/** A section that is still being filled. */
final class SectionDraft
{
    /** @var list<string> */
    public array $bookmarks = [];

    /** @var list<Block> */
    public array $blocks = [];

    public function __construct(
        public readonly int $level,
        public readonly ?int $parent,
        public readonly string $title,
        public readonly string $number = '',
    ) {}
}
