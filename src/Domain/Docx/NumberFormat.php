<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Turns a position in a list into the text Word prints. */
final class NumberFormat
{
    /** Word skips the letters that are not used for numbering. */
    private const RUSSIAN = ['а', 'б', 'в', 'г', 'д', 'е', 'ж', 'з', 'и', 'к', 'л', 'м', 'н', 'о', 'п', 'р', 'с', 'т', 'у', 'ф', 'х', 'ц', 'ч', 'ш', 'щ', 'ы', 'э', 'ю', 'я'];

    private const RUSSIAN_UPPER = ['А', 'Б', 'В', 'Г', 'Д', 'Е', 'Ж', 'З', 'И', 'К', 'Л', 'М', 'Н', 'О', 'П', 'Р', 'С', 'Т', 'У', 'Ф', 'Х', 'Ц', 'Ч', 'Ш', 'Щ', 'Ы', 'Э', 'Ю', 'Я'];

    private const ROMAN = [1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'];

    public static function print(int $number, string $format): string
    {
        return match ($format) {
            'lowerLetter' => self::letters($number, range('a', 'z')),
            'upperLetter' => self::letters($number, range('A', 'Z')),
            'lowerRoman' => self::roman($number),
            'upperRoman' => strtoupper(self::roman($number)),
            'russianLower' => self::letters($number, self::RUSSIAN),
            'russianUpper' => self::letters($number, self::RUSSIAN_UPPER),
            'decimalZero' => sprintf('%02d', $number),
            'none', 'bullet' => '',
            default => (string) $number,
        };
    }

    /**
     * After the last letter Word doubles them: y, z, aa, bb.
     *
     * @param list<string> $alphabet
     */
    private static function letters(int $number, array $alphabet): string
    {
        if ($number < 1) {
            return (string) $number;
        }

        $size = count($alphabet);

        return str_repeat($alphabet[($number - 1) % $size], intdiv($number - 1, $size) + 1);
    }

    private static function roman(int $number): string
    {
        if ($number < 1 || $number > 3999) {
            return (string) $number;
        }

        $text = '';

        foreach (self::ROMAN as $value => $sign) {
            $text .= str_repeat($sign, intdiv($number, $value));
            $number %= $value;
        }

        return $text;
    }
}
