<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;

defined('ABSPATH') || exit;

/** Lives only until it is known how the rest of its list looks. */
final class NumberedParagraph implements Block
{
    public function __construct(
        public readonly ListPosition $position,
        public readonly string $html,
    ) {}
}
