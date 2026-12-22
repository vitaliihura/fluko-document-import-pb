<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Content;

use Fluko\DocImport\Domain\Document\Html;
use Fluko\DocImport\Domain\Document\Marker;
use Fluko\DocImport\Domain\Document\MarkerKind;

defined('ABSPATH') || exit;

/** Puts the values of the site in place of the markers. */
final class Resolver
{
    public const MISSING_IMAGE = 'image';

    public static function resolve(string $html, int $position, SiteValues $site): string
    {
        $html = self::missingImages($html, $site);

        return Marker::replace($html, static fn(MarkerKind $kind, string $value): string => match ($kind) {
            MarkerKind::Page => self::address($value, $position, $site),
            MarkerKind::ImageId => (string) ($site->image($value)['id'] ?? 0),
            MarkerKind::ImageUrl => $site->image($value)['url'] ?? '',
            MarkerKind::Gap => self::gap($value, $site),
            MarkerKind::Number => Html::text($value),
            default => '',
        });
    }

    private static function address(string $value, int $position, SiteValues $site): string
    {
        [$target, $anchor] = explode('#', $value, 2) + [1 => ''];

        return $anchor !== '' && (int) $target === $position
            ? '#' . $anchor
            : ($site->address((int) $target) ?? '') . ($anchor === '' ? '' : '#' . $anchor);
    }

    private static function gap(string $kind, SiteValues $site): string
    {
        return '<strong>[' . Html::text($site->gap($kind)) . ']</strong>';
    }

    /** A block without its picture would show a broken image to visitors. */
    private static function missingImages(string $html, SiteValues $site): string
    {
        $key = Marker::capture(MarkerKind::ImageId);
        $html = Marker::rewrite(
            '~<!-- wp:image \\{"id":' . $key . '.*?<!-- /wp:image -->~su',
            static function (array $match) use ($site): string {
                if ($site->image(rawurldecode($match[1])) !== null) {
                    return $match[0];
                }

                preg_match('~<figcaption[^>]*>(.*)</figcaption>~su', $match[0], $caption);
                preg_match('~<figure id="([^"]*)"~', $match[0], $anchor);

                return BlockMarkup::paragraph(self::gap(self::MISSING_IMAGE, $site) . (isset($caption[1]) ? ' ' . $caption[1] : ''), $anchor[1] ?? '');
            },
            $html,
        );

        return Marker::rewrite(
            '~<img class="wp-image-' . $key . '"[^>]*>~u',
            static fn(array $match): string => $site->image(rawurldecode($match[1])) === null ? self::gap(self::MISSING_IMAGE, $site) : $match[0],
            $html,
        );
    }
}
