<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

defined('ABSPATH') || exit;

/** Finds texts that share many pairs of neighbouring words. */
final class Similarity
{
    /** Below this number of pairs two texts are alike by chance. */
    private const FEWEST = 6;

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     *
     * @return list<array{int, int, float}> Key on the left, key on the right, share from 0 to 1, the best first.
     */
    public static function pairs(array $left, array $right, float $threshold): array
    {
        $index = [];
        $sizes = [];

        foreach ($right as $key => $text) {
            $words = self::words($text);
            $sizes[$key] = count($words);

            foreach ($words as $pair => $_) {
                $index[$pair][] = $key;
            }
        }

        $pairs = [];

        foreach ($left as $key => $text) {
            $words = self::words($text);
            $common = [];

            foreach ($words as $pair => $_) {
                foreach ($index[$pair] ?? [] as $other) {
                    $common[$other] = ($common[$other] ?? 0) + 1;
                }
            }

            foreach ($common as $other => $count) {
                $share = 2 * $count / (count($words) + $sizes[$other]);

                if ($count >= self::FEWEST && $share >= $threshold) {
                    $pairs[] = [$key, $other, $share];
                }
            }
        }

        usort($pairs, static fn(array $a, array $b): int => $b[2] <=> $a[2] ?: $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        return $pairs;
    }

    /**
     * @return array<string, true>
     */
    private static function words(string $text): array
    {
        // Chinese and Japanese have no spaces, there a sign counts as a word.
        preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]|[\p{L}\p{N}]+/u', mb_strtolower($text), $match);
        $words = $match[0];
        $pairs = [];

        for ($index = 1, $count = count($words); $index < $count; $index++) {
            $pairs[$words[$index - 1] . ' ' . $words[$index]] = true;
        }

        return $pairs;
    }
}
