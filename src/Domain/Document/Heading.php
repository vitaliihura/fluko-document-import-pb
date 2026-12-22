<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Heading implements Block
{
    /**
     * @param int    $level  1 to 9, as in Word.
     * @param string $html   Text with inline markup and markers.
     * @param string $number Automatic number such as "2.1", which Word keeps outside the text.
     */
    public function __construct(
        public readonly int $level,
        public readonly string $html,
        public readonly string $number = '',
    ) {}

    public function text(): string
    {
        return Marker::plain($this->html);
    }
}
