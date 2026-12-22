<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Image;

defined('ABSPATH') || exit;

final class ParagraphContent
{
    /**
     * @param string                  $html     Empty when there is no visible text.
     * @param string                  $style    Style identifier.
     * @param list<Image|\DOMElement> $floating Pictures and text boxes, w:txbxContent, found in the paragraph.
     */
    public function __construct(
        public readonly string $html,
        public readonly string $style,
        public readonly int $headingLevel,
        public readonly ?ListPosition $position,
        public readonly array $floating,
    ) {}
}
