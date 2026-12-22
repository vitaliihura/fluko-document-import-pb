<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/**
 * Placeholder inside the text for what is known only later: page addresses,
 * anchors, uploaded pictures, note numbers. Two private use characters frame
 * it, and the reader removes them from the text of the document.
 */
final class Marker
{
    private const OPEN = "\u{E000}";
    private const CLOSE = "\u{E001}";

    private const PATTERN = '/' . self::OPEN . '([a-z]+):([^' . self::CLOSE . ']*)' . self::CLOSE . '/u';

    public static function make(MarkerKind $kind, string $value): string
    {
        // Encoded, so a bookmark name can hold neither a tag nor a quote.
        return self::OPEN . $kind->value . ':' . rawurlencode($value) . self::CLOSE;
    }

    /**
     * @param callable(MarkerKind, string): string $replacement
     */
    public static function replace(string $html, callable $replacement): string
    {
        return self::rewrite(
            self::PATTERN,
            static function (array $match) use ($replacement): string {
                $kind = MarkerKind::tryFrom($match[1]);

                return $kind === null ? '' : $replacement($kind, rawurldecode($match[2]));
            },
            $html,
        );
    }

    /**
     * Gives links inside the document their address. A link without one loses
     * the tag and keeps the text.
     *
     * @param callable(string): ?string $address By bookmark.
     */
    public static function replaceLinks(string $html, callable $address): string
    {
        return self::rewrite(
            '~<a href="' . self::capture(MarkerKind::Link) . '">(.*?)</a>~su',
            static function (array $match) use ($address): string {
                $href = $address(rawurldecode($match[1]));

                return $href === null ? $match[2] : '<a href="' . $href . '">' . $match[2] . '</a>';
            },
            $html,
        );
    }

    /** Part of an expression that finds markers of one kind and catches the encoded value. */
    public static function capture(MarkerKind $kind): string
    {
        return self::OPEN . $kind->value . ':([^' . self::CLOSE . ']*)' . self::CLOSE;
    }

    /**
     * An error of the expression must not turn into an empty page.
     *
     * @param callable(array<array-key, string>): string $replacement
     */
    public static function rewrite(string $pattern, callable $replacement, string $html): string
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log.
        return preg_replace_callback($pattern, $replacement, $html) ?? throw new \RuntimeException('Text could not be processed: ' . preg_last_error_msg());
    }

    /** Text for a title or a comparison: no tags, no markers, single spaces. */
    public static function plain(string $html): string
    {
        $html = str_replace('<br>', ' ', self::replace($html, static fn(): string => ''));
        $text = html_entity_decode((string) preg_replace('/<[^>]*>/', '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    /** True when a reader would see something: text, a picture, a note or a gap. */
    public static function isVisible(string $html): bool
    {
        if (self::plain($html) !== '') {
            return true;
        }

        $visible = false;
        self::replace($html, static function (MarkerKind $kind) use (&$visible): string {
            $visible = $visible || in_array($kind, [MarkerKind::Image, MarkerKind::Note, MarkerKind::Gap], true);

            return '';
        });

        return $visible;
    }

    public static function bookmarksOf(string $html): string
    {
        return implode('', array_map(static fn(string $name): string => self::make(MarkerKind::Bookmark, $name), self::values($html, MarkerKind::Bookmark)));
    }

    /**
     * @return list<string>
     */
    public static function values(string $html, MarkerKind $wanted): array
    {
        $found = [];
        self::replace($html, static function (MarkerKind $kind, string $value) use (&$found, $wanted): string {
            if ($kind === $wanted) {
                $found[] = $value;
            }

            return '';
        });

        return $found;
    }

    public static function clean(string $text): string
    {
        return str_replace([self::OPEN, self::CLOSE], '', $text);
    }
}
