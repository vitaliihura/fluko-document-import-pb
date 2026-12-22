<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain;

use Fluko\DocImport\Domain\Document\DocumentReader;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Docx\DocumentIssue;
use Fluko\DocImport\Domain\Docx\DocxReader;
use Fluko\DocImport\Domain\Docx\Package;
use Fluko\DocImport\Domain\Markdown\MarkdownReader;

defined('ABSPATH') || exit;

/**
 * Every source is an archive: a Word file is one, and Markdown is put into one
 * together with its pictures. What is inside decides how to read it.
 */
enum SourceFormat
{
    case Word;
    case Markdown;

    /**
     * @throws DocumentError
     */
    public static function of(Package $package): self
    {
        return match (true) {
            $package->has('_rels/.rels') => self::Word,
            MarkdownReader::files($package) !== [] => self::Markdown,
            default => DocumentError::raise(DocumentIssue::NotDocx),
        };
    }

    /**
     * @param array<array-key, mixed> $state Of a reader that stopped halfway.
     *
     * @throws DocumentError
     */
    public static function reader(Package $package, array $state = []): DocumentReader
    {
        return self::of($package) === self::Word ? DocxReader::open($package, $state) : MarkdownReader::open($package, $state);
    }

    /** Name of a file without the endings that are known here. */
    public static function title(string $fileName): string
    {
        return (string) preg_replace('/\.(?:docx|md|markdown|zip|pdf)$/i', '', $fileName);
    }
}
