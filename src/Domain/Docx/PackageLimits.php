<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** A small archive can unpack into gigabytes, so sizes are checked before reading. */
final class PackageLimits
{
    /**
     * @param int $xmlBytes Of a part that is read as a whole. The text itself is read piece by piece.
     */
    public function __construct(
        public readonly int $unpackedBytes = 500 * 1024 * 1024,
        public readonly int $xmlBytes = 64 * 1024 * 1024,
        public readonly int $parts = 20000,
    ) {}
}
