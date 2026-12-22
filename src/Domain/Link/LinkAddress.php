<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Link;

defined('ABSPATH') || exit;

/** Where a file behind a link can be downloaded from. */
final class LinkAddress
{
    /** @return string|null Null when the address cannot lead to a file. */
    public static function download(string $url): ?string
    {
        $url = trim($url);

        if (preg_match('~^https://[^\s/]+/\S+$~i', $url) !== 1) {
            return null;
        }

        if (self::isGoogle($url)) {
            // A page made with "Publish to the web" has no file behind it.
            return preg_match('~^https://docs\.google\.com/document/(?:u/\d+/)?d/(?!e/)([\w-]{20,})~i', $url, $match) === 1
                ? 'https://docs.google.com/document/d/' . $match[1] . '/export?format=docx'
                : null;
        }

        // The page of a file on GitHub, not the file itself.
        return (string) preg_replace('~^(https://github\.com/[^/]+/[^/]+)/blob/~i', '$1/raw/', $url);
    }

    public static function isGoogle(string $url): bool
    {
        return preg_match('~^https://docs\.google\.com/~i', trim($url)) === 1;
    }
}
