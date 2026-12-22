<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Markdown;

use Fluko\DocImport\Domain\Document\Block;
use Fluko\DocImport\Domain\Document\Document;
use Fluko\DocImport\Domain\Document\DocumentReader;
use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Docx\DocumentError;
use Fluko\DocImport\Domain\Docx\Note;
use Fluko\DocImport\Domain\Docx\Package;

defined('ABSPATH') || exit;

/**
 * Reads an archive with Markdown files and pictures into the same blocks a
 * Word file gives. Several files, as wikis export them, become one document.
 */
final class MarkdownReader implements DocumentReader
{
    private const FILE = '/\.(?:md|markdown)$/i';

    /** @var list<Block> */
    private array $blocks = [];
    private int $done = 0;

    /**
     * @param array<string, Source> $sources By file.
     */
    private function __construct(
        private readonly array $sources,
        private readonly Findings $findings,
        private readonly InlineParser $inline,
    ) {}

    /**
     * Files with text, a start page of a folder before the rest of it.
     *
     * @return list<string>
     */
    public static function files(Package $package): array
    {
        $files = array_values(array_filter(
            $package->names(),
            static fn(string $name): bool => preg_match(self::FILE, $name) === 1 && preg_match('~(^|/)(?:\.|__MACOSX/)~', $name) !== 1,
        ));
        $order = static fn(string $name): string => (string) preg_replace('~(^|/)(?:index|readme)(\.\w+)$~i', '$1 $2', $name);
        usort($files, static fn(string $a, string $b): int => strnatcasecmp($order($a), $order($b)));

        return $files;
    }

    /**
     * @param array<array-key, mixed> $state Of a reader that stopped halfway.
     *
     * @throws DocumentError
     */
    public static function open(Package $package, array $state = []): self
    {
        $files = self::files($package);
        $sources = [];

        // Links and notes may be used before the line that explains them.
        foreach ($files as $file) {
            $sources[$file] = Source::of($package->text($file));
        }

        $findings = new Findings();
        $findings->restore(is_array($state['findings'] ?? null) ? $state['findings'] : []);
        $inline = new InlineParser($package, $findings, $files);
        $inline->restore(is_array($state['inline'] ?? null) ? $state['inline'] : []);
        $reader = new self($sources, $findings, $inline);
        $reader->done = is_int($state['paragraphs'] ?? null) ? $state['paragraphs'] : 0;

        return $reader;
    }

    /**
     * @throws DocumentError
     */
    public static function read(Package $package): Document
    {
        $reader = self::open($package);
        $reader->advance(static fn(): bool => false);

        return $reader->document($reader->takeBlocks());
    }

    public function advance(callable $isSpent): bool
    {
        foreach ($this->pieces() as $number => [$file, $piece, $lines]) {
            if ($number < $this->done) {
                continue;
            }

            $this->inline->enter($file, $this->sources[$file]->links);

            if (is_int($piece)) {
                // Links to the file lead to its beginning.
                $piece > 0 || $this->inline->keep($this->findings->bookmark($file));
                array_push($this->blocks, ...(new BlockParser($this->inline, $this->findings))->parse($lines));
            } elseif ($this->findings->hasNote("$file:$piece")) {
                $this->blocks[] = new Note("$file:$piece", $this->inline->html(implode("\n", $lines)));
            }

            $this->done = $number + 1;

            if ($isSpent()) {
                return false;
            }
        }

        return true;
    }

    public function takeBlocks(): array
    {
        $blocks = $this->blocks;
        $this->blocks = [];

        return $blocks;
    }

    public function state(): array
    {
        return [
            'paragraphs' => $this->done,
            'total' => iterator_count($this->pieces()),
            'findings' => $this->findings->state(),
            'inline' => $this->inline->state(),
        ];
    }

    public function document(array $blocks): Document
    {
        $notes = [];
        $text = [];

        foreach ($blocks as $block) {
            if ($block instanceof Note) {
                $notes[$block->id] = $block->html;
            } else {
                $text[] = $block;
            }
        }

        $title = implode('', array_slice(array_filter(array_map(static fn(Source $source): string => $source->title, array_values($this->sources))), 0, 1));

        return new Document($title, $text, $notes, $this->findings->inlineImages(), $this->findings->losses(), $this->findings->linkTargets());
    }

    /**
     * Texts of all files, then the notes: a note is read only when something
     * refers to it.
     *
     * @return \Generator<int, array{string, int|string, list<string>}> File, number of the piece or name of the note, lines.
     */
    private function pieces(): \Generator
    {
        $number = 0;

        foreach ($this->sources as $file => $source) {
            foreach ($source->pieces as $piece => $lines) {
                yield $number++ => [$file, $piece, $lines];
            }
        }

        foreach ($this->sources as $file => $source) {
            foreach ($source->notes as $note => $lines) {
                yield $number++ => [$file, (string) $note, $lines];
            }
        }
    }
}
