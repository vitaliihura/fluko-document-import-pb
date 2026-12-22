<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Instruction of a Word field, for example `REF _Ref123 \h`. */
final class FieldCode
{
    private const WITH_VALUE = ['HYPERLINK' => ['\\l', '\\o', '\\t']];

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $switches
     */
    private function __construct(
        public readonly string $name,
        private readonly array $arguments,
        private readonly array $switches,
    ) {}

    public static function parse(string $instruction): self
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/u', $instruction, $matches, PREG_SET_ORDER);
        $words = array_map(
            // Inside quotes a backslash protects the next character.
            static fn(array $match): string => $match[2] ?? (string) preg_replace('/\\\\(.)/u', '$1', $match[1] ?? ''),
            $matches,
        );
        $name = strtoupper((string) array_shift($words));
        $arguments = [];
        $switches = [];

        while ($words !== []) {
            $word = array_shift($words);

            if (preg_match('/^\\\\[a-z@*#!]$/i', $word) !== 1) {
                $arguments[] = $word;
            } elseif (in_array(strtolower($word), self::WITH_VALUE[$name] ?? [], true)) {
                $switches[strtolower($word)] = (string) array_shift($words);
            } else {
                $switches[strtolower($word)] = '';
            }
        }

        return new self($name, $arguments, $switches);
    }

    /** Contents, list of tables or index: a page builds its own. */
    public function isGeneratedList(): bool
    {
        return in_array($this->name, ['TOC', 'TOA', 'INDEX'], true);
    }

    /** Web address of a link field. */
    public function address(): string
    {
        return $this->name === 'HYPERLINK' ? $this->arguments[0] ?? '' : '';
    }

    /** Bookmark the field leads to. */
    public function bookmark(): string
    {
        if ($this->name === 'HYPERLINK') {
            return $this->switches['\\l'] ?? '';
        }

        return in_array($this->name, ['REF', 'PAGEREF', 'NOTEREF'], true) && isset($this->switches['\\h'])
            ? $this->arguments[0] ?? ''
            : '';
    }
}
