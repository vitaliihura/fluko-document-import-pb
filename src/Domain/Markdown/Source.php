<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Markdown;

defined('ABSPATH') || exit;

/** Text of one file without the lines a reader never sees. */
final class Source
{
    /**
     * @param string                      $title From the settings at the top of the file.
     * @param list<list<string>>          $pieces Lines, a new piece at every heading.
     * @param array<string, string>       $links Addresses by the name of a reference.
     * @param array<string, list<string>> $notes Lines of the footnotes.
     */
    private function __construct(
        public readonly string $title,
        public readonly array $pieces,
        public readonly array $links,
        public readonly array $notes,
    ) {}

    public static function of(string $text): self
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) preg_replace('/^\x{FEFF}/u', '', $text));
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F]/', '', $text);
        $title = '';

        if (preg_match('/^---\n(.*?)\n(?:---|\.\.\.)\n/s', $text . "\n", $settings) === 1) {
            $text = substr($text, strlen($settings[0]));
            $title = preg_match('/^title:\s*(.+)$/mi', $settings[1], $match) === 1 ? trim($match[1], " \t\"'") : '';
        }

        $pieces = [[]];
        $links = [];
        $notes = [];
        $fence = '';
        $note = null;
        $wasEmpty = true;

        foreach (explode("\n", $text) as $line) {
            // A tab reaches the next column that divides by four.
            while (($tab = strpos($line, "\t")) !== false) {
                $line = substr_replace($line, str_repeat(' ', 4 - $tab % 4), $tab, 1);
            }

            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = $fence === '' ? $match[1] : (str_starts_with($match[1], $fence) ? '' : $fence);
            }

            if ($fence === '' && preg_match('/^ {0,3}\[\^([^\]\s]+)\]:\s*(.*)$/', $line, $match) === 1) {
                $note = $match[1];
                $notes[$note] = [$match[2]];
            } elseif ($note !== null && $line !== '' && ($line[0] === ' ' || ! $wasEmpty)) {
                $notes[$note][] = trim($line);
            } elseif ($note !== null && trim($line) === '') {
                $notes[$note][] = '';
            } elseif ($fence === '' && preg_match('/^ {0,3}\[([^\]^][^\]]*)\]:\s*(?:<([^>]*)>|(\S+))(?:\s+["\'(].*["\')])?\s*$/', $line, $match) === 1) {
                $links[mb_strtolower($match[1])] ??= ($match[2] ?? '') . ($match[3] ?? '');
            } else {
                $note = null;

                if ($fence === '' && $wasEmpty && preg_match('/^#{1,6} /', $line) === 1) {
                    $pieces[] = [];
                }

                $pieces[array_key_last($pieces)][] = $line;
            }

            $wasEmpty = trim($line) === '';
        }

        return new self($title, $pieces, $links, array_map(self::trim(...), $notes));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function trim(array $lines): array
    {
        return explode("\n", trim(implode("\n", $lines)));
    }
}
