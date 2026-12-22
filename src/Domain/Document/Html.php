<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** Escaping without WordPress, the same way the block editor writes it. */
final class Html
{
    public static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function attribute(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Paths on the author's disk and script addresses lead nowhere on a site. */
    public static function isPublic(string $address): bool
    {
        return preg_match('~^(?:(?:https?|ftp)://|mailto:|tel:|sms:|/(?!/))~i', trim($address)) === 1;
    }
}
