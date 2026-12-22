<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

defined('ABSPATH') || exit;

/** A page as it is on the site now. */
final class SitePage
{
    /**
     * @param string $title As WordPress stored it.
     * @param string $hash  Of the text.
     */
    public function __construct(
        public readonly string $title,
        public readonly string $hash,
    ) {}
}
