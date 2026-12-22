<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** Lives only until it finds its picture or table. */
final class Caption implements Block
{
    public function __construct(public readonly string $html) {}
}
