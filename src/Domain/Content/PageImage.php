<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** A picture file of the document, one for all places that show it. */
final class PageImage
{
    /**
     * @param string $key      The same for the same content.
     * @param string $part     Name inside the package.
     * @param int    $position First page that shows the picture.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $part,
        public readonly string $type,
        public readonly string $alt,
        public readonly int $position,
    ) {}
}
