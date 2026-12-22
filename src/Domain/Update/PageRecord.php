<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

defined('ABSPATH') || exit;

/** What the plugin remembers about a page to recognise changes on both sides. */
final class PageRecord
{
    /**
     * @param string $title      Title in the file, without the number.
     * @param string $prefix     Number of the heading with a space after it, or nothing.
     * @param string $name       Title given in the preview, the same as $title when nothing was given.
     * @param string $shown      Title of the page as WordPress stored it.
     * @param string $text       Start of the text in the file.
     * @param int    $parentId   Page above according to the file.
     * @param int    $order      Order according to the file.
     * @param string $sourceHash Of the section in the file.
     * @param string $savedHash  Of the text from the file as WordPress stored it.
     * @param string $sentHash   Of the text as it was given to WordPress.
     * @param string $leftHash   Of the page after the import, to see what people changed since.
     * @param bool   $isMissing  The section is not in the last version of the file.
     */
    public function __construct(
        public readonly int $pageId,
        public readonly int $documentId,
        public readonly int $position,
        public readonly string $title,
        public readonly string $prefix,
        public readonly string $name,
        public readonly string $shown,
        public readonly string $text,
        public readonly int $parentId,
        public readonly int $order,
        public readonly string $sourceHash,
        public readonly string $savedHash,
        public readonly string $sentHash,
        public readonly string $leftHash,
        public readonly bool $isMissing = false,
    ) {}

    /**
     * @param array<string, scalar> $changes
     */
    public function with(array $changes): self
    {
        return self::fromArray($changes + $this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $string = static fn(string $key): string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';

        return new self(
            (int) $string('pageId'),
            (int) $string('documentId'),
            (int) $string('position'),
            $string('title'),
            $string('prefix'),
            $string('name'),
            $string('shown'),
            $string('text'),
            (int) $string('parentId'),
            (int) $string('order'),
            $string('sourceHash'),
            $string('savedHash'),
            $string('sentHash'),
            $string('leftHash'),
            (bool) $string('isMissing'),
        );
    }
}
