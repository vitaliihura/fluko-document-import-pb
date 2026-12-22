<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

final class ImportError extends \RuntimeException
{
    private function __construct(public readonly ImportIssue $issue)
    {
        parent::__construct($issue->value);
    }

    /**
     * @throws self
     */
    public static function raise(ImportIssue $issue): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed word, the screen prints its own sentence.
        throw new self($issue);
    }
}
