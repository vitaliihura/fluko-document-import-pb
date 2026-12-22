<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

defined('ABSPATH') || exit;

/** Text of a page line by line, to compare two versions without the markup. */
final class PlainLines
{
    /**
     * @return list<string>
     */
    public static function of(string $html): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        // A space between the cells of a table, a new line after everything else.
        $html = (string) preg_replace('~\s*</t[dh]>\s*~i', ' | ', str_replace(["\r", "\n"], ' ', $html));
        $html = (string) preg_replace('~</(?:p|h[1-6]|li|tr|figcaption|figure|pre|blockquote)>|<br\s*/?>|<(?:ul|ol)\b[^>]*>~i', "\n", $html);
        $lines = array_map(
            static fn(string $line): string => trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', '', $line), ENT_QUOTES | ENT_HTML5, 'UTF-8')), ' |'),
            explode("\n", $html),
        );

        return array_values(array_filter($lines, static fn(string $line): bool => $line !== ''));
    }
}
