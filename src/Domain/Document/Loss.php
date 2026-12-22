<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Loss
{
    /**
     * @param string $section Text of the nearest heading above, empty before the first one.
     * @param string $sample  Short piece of the content to recognise it by.
     */
    public function __construct(
        public readonly LossKind $kind,
        public readonly string $section,
        public readonly string $sample = '',
    ) {}
}
