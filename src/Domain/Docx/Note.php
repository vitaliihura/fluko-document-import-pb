<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;

defined('ABSPATH') || exit;

/** Text of a footnote or an endnote on its way to the document. */
final class Note implements Block
{
    /**
     * @param string $id Value of its marker.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $html,
    ) {}
}
