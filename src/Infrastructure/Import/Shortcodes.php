<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Document\Marker;

defined('ABSPATH') || exit;

/** Text like [gallery] in a document is text, WordPress must not run it. */
final class Shortcodes
{
    public static function escape(string $html): string
    {
        global $shortcode_tags;

        if (! str_contains($html, '[') || ! is_array($shortcode_tags) || $shortcode_tags === []) {
            return $html;
        }

        $names = implode('|', array_map(static fn(int|string $name): string => preg_quote((string) $name, '~'), array_keys($shortcode_tags)));

        return Marker::rewrite('~\\[(?=/?(?:' . $names . ')(?![\\w-]))~', static fn(): string => '&#091;', $html);
    }
}
