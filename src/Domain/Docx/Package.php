<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/**
 * The .docx file as a zip archive. Every part is checked for size and for a
 * document type declaration before it is parsed, and nothing is unpacked to
 * the disk.
 */
final class Package
{
    private const HEAD = 4096;
    private const STRICT = 'purl.oclc.org/ooxml';
    private const PARSE = LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE;

    /** Files saved as Strict Open XML use other names for the same elements. */
    private const STRICT_NAMES = [
        'http://purl.oclc.org/ooxml/wordprocessingml/main' => Xml::W,
        'http://purl.oclc.org/ooxml/officeDocument/relationships' => Xml::R,
        'http://purl.oclc.org/ooxml/drawingml/main' => Xml::A,
        'http://purl.oclc.org/ooxml/drawingml/wordprocessingDrawing' => Xml::WP,
    ];

    private function __construct(
        private readonly string $file,
        private readonly \ZipArchive $zip,
        private readonly PackageLimits $limits,
    ) {}

    /**
     * @throws DocumentError
     */
    public static function open(string $file, PackageLimits $limits = new PackageLimits()): self
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- first bytes of a local file.
        $start = is_file($file) && is_readable($file) ? file_get_contents($file, false, null, 0, 8) : false;

        if ($start === false || $start === '') {
            DocumentError::raise(DocumentIssue::Unreadable);
        }

        // Word 97-2003 files and password protected .docx files share this container.
        if ($start === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
            $isEncrypted = str_contains((string) file_get_contents($file), implode("\0", str_split('EncryptedPackage')));

            DocumentError::raise($isEncrypted ? DocumentIssue::Encrypted : DocumentIssue::OldFormat);
        }

        $zip = new \ZipArchive();

        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            DocumentError::raise(str_starts_with($start, 'PK') ? DocumentIssue::Broken : DocumentIssue::NotDocx);
        }

        $package = new self($file, $zip, $limits);
        $package->checkSize();

        return $package;
    }

    /**
     * Name of the main text part. Usually word/document.xml, but Word itself
     * sometimes writes word/document2.xml.
     *
     * @throws DocumentError
     */
    public function mainPart(): string
    {
        $main = $this->relationships('')->ofType('officeDocument');

        if ($main === null || ! $this->has($main) || ! str_starts_with($main, 'word/')) {
            DocumentError::raise(DocumentIssue::NotDocx);
        }

        return $main;
    }

    /**
     * @param string $part Empty for the relationships of the package itself.
     *
     * @throws DocumentError
     */
    public function relationships(string $part): Relationships
    {
        $folder = str_contains($part, '/') ? substr($part, 0, (int) strrpos($part, '/') + 1) : '';

        return Relationships::fromXml($this->xml($folder . '_rels/' . substr($part, strlen($folder)) . '.rels'), $folder);
    }

    public function has(string $part): bool
    {
        return $this->zip->locateName($part) !== false;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];

        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $names[] = (string) $this->zip->getNameIndex($index);
        }

        return $names;
    }

    /**
     * A file with plain text.
     *
     * @throws DocumentError
     */
    public function text(string $part): string
    {
        $stat = $this->zip->statName($part);

        if ($stat === false || $stat['size'] > $this->limits->xmlBytes) {
            DocumentError::raise($stat === false ? DocumentIssue::Broken : DocumentIssue::TooLarge, $part);
        }

        $text = $this->zip->getFromName($part);

        return $text !== false && preg_match('//u', $text) === 1 ? $text : DocumentError::raise(DocumentIssue::NotUtf8, $part);
    }

    /** By content: the extension is not always right. Null when browsers do not show it. */
    public function pictureType(string $part): ?string
    {
        $start = $this->start($part);

        return match (true) {
            str_starts_with($start, "\x89PNG") => 'png',
            str_starts_with($start, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($start, 'GIF8') => 'gif',
            str_starts_with($start, 'RIFF') && substr($start, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    /** Same for the same content: Word renumbers its pictures on every save. */
    public function fingerprint(string $part): string
    {
        $stat = $this->zip->statName($part);

        return $stat === false ? '' : sprintf('%08x-%d', $stat['crc'], $stat['size']);
    }

    /** First bytes of a part, enough to recognise a picture. */
    public function start(string $part, int $length = 16): string
    {
        return (string) $this->zip->getFromName($part, $length);
    }

    /**
     * @return resource|null
     */
    public function stream(string $part)
    {
        $stream = $this->zip->getStream($part);

        return $stream === false ? null : $stream;
    }

    /**
     * @throws DocumentError
     */
    public function xml(string $part): ?\DOMElement
    {
        $source = $this->source($part);

        if ($source === null) {
            return null;
        }

        $document = new \DOMDocument();

        if (! self::quietly(static fn(): bool => $document->loadXML($source, self::PARSE)) || $document->documentElement === null) {
            DocumentError::raise(DocumentIssue::Broken, $part);
        }

        return $document->documentElement;
    }

    /**
     * A part of any size, read straight from the archive.
     *
     * @throws DocumentError
     */
    public function reader(string $part): \XMLReader
    {
        $start = $this->start($part, self::HEAD);
        $reader = new \XMLReader();
        // The address of a stream ends at the first "#", and the old names of
        // the strict format have to be replaced in the text itself.
        $address = str_contains($this->file, '#') || str_contains($start, self::STRICT) ? '' : 'zip://' . $this->file . '#' . $part;

        if (! $this->has($part) || self::isOddlyEncoded($start)) {
            DocumentError::raise(DocumentIssue::Broken, $part);
        }

        $source = $address === '' ? $this->source($part) : null;
        $isOpen = self::quietly(static fn(): bool => ($source === null ? $reader->open($address, null, self::PARSE) : $reader->XML($source, null, self::PARSE)) === true);

        return $isOpen ? $reader : DocumentError::raise(DocumentIssue::Broken, $part);
    }

    /** Number of paragraphs, counted without parsing: only the progress bar needs it. */
    public function countParagraphs(string $part): int
    {
        $stream = $this->stream($part);
        $count = 0;
        $end = '';

        while ($stream !== null && ! feof($stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- a part of an archive, WP_Filesystem cannot read it.
            $chunk = $end . fread($stream, 1024 * 1024);
            $count += substr_count($chunk, '</w:p>');
            // A tag cut in two by the border of a chunk, but never a whole one.
            $end = substr($chunk, -5);
        }

        return $count;
    }

    /**
     * @throws DocumentError
     */
    private function source(string $part): ?string
    {
        $stat = $this->zip->statName($part);

        if ($stat === false) {
            return null;
        }

        if ($stat['size'] > $this->limits->xmlBytes) {
            DocumentError::raise(DocumentIssue::TooLarge, $part);
        }

        $source = $this->zip->getFromName($part);

        if ($source === false) {
            DocumentError::raise(DocumentIssue::Broken, $part);
        }

        if (str_contains($source, "\0") || self::isOddlyEncoded($source)) {
            DocumentError::raise(DocumentIssue::Broken, $part);
        }

        if (stripos($source, '<!DOCTYPE') !== false) {
            DocumentError::raise(DocumentIssue::Forbidden, $part);
        }

        return str_contains($source, self::STRICT) ? strtr($source, self::STRICT_NAMES) : $source;
    }

    /**
     * Another encoding could hide a declaration from the check. Office
     * programs always write UTF-8.
     */
    private static function isOddlyEncoded(string $source): bool
    {
        return str_contains(substr($source, 0, self::HEAD), "\0")
            || preg_match('/^\s*<\?xml[^>]*encoding\s*=\s*["\'](?!utf-8["\']|us-ascii["\'])/i', substr($source, 0, 300)) === 1;
    }

    /**
     * @throws DocumentError
     */
    private function checkSize(): void
    {
        $total = 0;

        if ($this->zip->numFiles > $this->limits->parts) {
            DocumentError::raise(DocumentIssue::TooLarge);
        }

        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $stat = $this->zip->statIndex($index);
            $total += $stat === false ? 0 : $stat['size'];
        }

        if ($total > $this->limits->unpackedBytes) {
            DocumentError::raise(DocumentIssue::TooLarge);
        }
    }

    /**
     * Parser warnings turn into a DocumentError, not into lines in the log.
     * XMLReader raises some of them as PHP warnings past the libxml settings.
     *
     * @param callable(): bool $parse
     */
    public static function quietly(callable $parse): bool
    {
        $previous = libxml_use_internal_errors(true);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- restored right after the call.
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $result = $parse();
        } finally {
            restore_error_handler();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $result;
    }
}
