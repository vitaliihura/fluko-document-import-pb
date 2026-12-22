<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

defined('ABSPATH') || exit;

/** What the screen shows between two steps. */
final class Progress
{
    /**
     * @param bool $isBusy Another request works on the same import right now.
     */
    public function __construct(
        public readonly ImportState $state,
        public readonly int $done,
        public readonly int $total,
        public readonly bool $isBusy = false,
    ) {}
}
