<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** Everything a page needs, except addresses that exist only on the site. */
final class PageContent
{
    /**
     * @param string                                  $prefix    Number of the heading with a space after it, or nothing.
     * @param string                                  $name      Title without the number, for the address: numbers shift, addresses stay.
     * @param string                                  $source    Title in the file, also without the number.
     * @param string                                  $markup    Blocks with markers for addresses, pictures and gaps.
     * @param list<array{id: string, content: string}> $notes     In the order of the text.
     * @param bool                                    $listsPages The page shows a list of the pages under it.
     * @param string                                  $text      Start of the plain text, to recognise the section in the next version of the file.
     * @param string                                  $hash      Changes only together with the text of the section.
     */
    public function __construct(
        public readonly int $position,
        public readonly ?int $parent,
        public readonly string $prefix,
        public readonly string $name,
        public readonly string $source,
        public readonly string $markup,
        public readonly array $notes,
        public readonly bool $listsPages,
        public readonly string $text,
        public readonly string $hash,
    ) {}

    public function title(): string
    {
        return $this->prefix . $this->name;
    }

    public function titled(string $prefix, string $name): self
    {
        return new self($this->position, $this->parent, $prefix, $name, $this->source, $this->markup, $this->notes, $this->listsPages, $this->text, $this->hash);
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
        $string = static fn(string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';
        $notes = [];

        foreach (is_array($data['notes'] ?? null) ? $data['notes'] : [] as $note) {
            if (is_array($note) && is_string($note['id'] ?? null) && is_string($note['content'] ?? null)) {
                $notes[] = ['id' => $note['id'], 'content' => $note['content']];
            }
        }

        return new self(
            is_int($data['position'] ?? null) ? $data['position'] : 0,
            is_int($data['parent'] ?? null) ? $data['parent'] : null,
            $string('prefix'),
            $string('name'),
            $string('source'),
            $string('markup'),
            $notes,
            ($data['listsPages'] ?? null) === true,
            $string('text'),
            $string('hash'),
        );
    }
}
