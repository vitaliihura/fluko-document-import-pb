<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

final class DocumentError extends \RuntimeException
{
    private function __construct(public readonly DocumentIssue $issue, string $detail = '')
    {
        parent::__construct($detail === '' ? $issue->value : $issue->value . ': ' . $detail);
    }

    /**
     * @throws self
     */
    public static function raise(DocumentIssue $issue, string $detail = ''): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log, the screen prints its own sentence.
        throw new self($issue, $detail);
    }
}
