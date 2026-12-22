<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Image implements Block
{
    /**
     * @param string $part Name of the file inside the package.
     * @param string $type Extension by content: png, jpg, gif or webp.
     */
    public function __construct(
        public readonly string $part,
        public readonly string $type,
        public readonly string $alt = '',
        public readonly string $caption = '',
    ) {}

    public function withCaption(string $caption): self
    {
        return new self($this->part, $this->type, $this->alt, $caption);
    }
}
