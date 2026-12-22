<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/** A file downloaded into the work folder. */
final class LinkFile
{
    /**
     * @param string $workFile Name in the work folder.
     * @param string $name     Name of the file at its source.
     * @param string $mark     The same for the same content.
     */
    public function __construct(
        public readonly string $workFile,
        public readonly string $name,
        public readonly string $mark,
    ) {}
}
