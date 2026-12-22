<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Characters of the symbol fonts that have an ordinary equivalent. */
final class SymbolFont
{
    private const SIGNS = [
        'wingdings' => [
            0x6F => "\u{2610}", 0x71 => "\u{2610}", 0xA8 => "\u{2610}", 0xFD => "\u{2612}", 0xFE => "\u{2611}", 0xFB => "\u{2717}", 0xFC => "\u{2713}",
            0x6C => "\u{25CF}", 0x6E => "\u{25A0}", 0x9F => "\u{2022}", 0xA7 => "\u{25AA}", 0x76 => "\u{2756}", 0xD8 => "\u{27A2}",
            0xDF => "\u{2190}", 0xE0 => "\u{2192}", 0xE1 => "\u{2191}", 0xE2 => "\u{2193}", 0xE8 => "\u{2794}", 0x4A => "\u{263A}", 0x28 => "\u{260E}", 0x2A => "\u{2709}",
        ],
        'symbol' => [
            0x61 => "\u{03B1}", 0x62 => "\u{03B2}", 0x67 => "\u{03B3}", 0x64 => "\u{03B4}", 0x65 => "\u{03B5}", 0x68 => "\u{03B7}", 0x71 => "\u{03B8}", 0x6C => "\u{03BB}",
            0x6D => "\u{03BC}", 0x70 => "\u{03C0}", 0x72 => "\u{03C1}", 0x73 => "\u{03C3}", 0x74 => "\u{03C4}", 0x6A => "\u{03C6}", 0x77 => "\u{03C9}",
            0x44 => "\u{0394}", 0x53 => "\u{03A3}", 0x46 => "\u{03A6}", 0x57 => "\u{03A9}",
            0xA3 => "\u{2264}", 0xB3 => "\u{2265}", 0xB9 => "\u{2260}", 0xBB => "\u{2248}", 0xB1 => "\u{00B1}", 0xB4 => "\u{00D7}", 0xB8 => "\u{00F7}", 0xB0 => "\u{00B0}",
            0xB7 => "\u{2022}", 0xA5 => "\u{221E}", 0xD6 => "\u{221A}", 0xE5 => "\u{2211}", 0xF2 => "\u{222B}", 0xAC => "\u{2190}", 0xAE => "\u{2192}", 0xAD => "\u{2191}", 0xAF => "\u{2193}",
        ],
    ];

    /** @param string $code Hexadecimal code, usually shifted to the private use area: F0FC. */
    public static function sign(string $font, string $code): ?string
    {
        $number = (int) hexdec($code);

        if ($number >= 0xF000 && $number <= 0xF0FF) {
            $number -= 0xF000;
        } elseif ($number > 0xFF) {
            return html_entity_decode('&#' . $number . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return self::SIGNS[strtolower($font)][$number] ?? null;
    }
}
