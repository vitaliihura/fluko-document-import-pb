<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** What only the site knows. */
interface SiteValues
{
    /** Escaped address of a page of the document, null when there is none. */
    public function address(int $position): ?string;

    /**
     * @return array{id: int, url: string}|null Null when the picture could not be saved.
     */
    public function image(string $key): ?array;

    /** Text for a place that cannot be moved to a page. */
    public function gap(string $kind): string;
}
