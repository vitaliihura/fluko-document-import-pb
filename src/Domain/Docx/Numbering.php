<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\ListStyle;

defined('ABSPATH') || exit;

/**
 * Counts numbered paragraphs the way Word does. Numbers are not stored in the
 * document: each one follows from all paragraphs of the same list before it.
 */
final class Numbering
{
    private const STYLES = [
        'decimal' => ListStyle::Decimal,
        'lowerLetter' => ListStyle::LowerLetter,
        'upperLetter' => ListStyle::UpperLetter,
        'lowerRoman' => ListStyle::LowerRoman,
        'upperRoman' => ListStyle::UpperRoman,
    ];

    /** @var array<string, array<int, int>> Current numbers by list and level. */
    private array $counters = [];

    /** @var array<string, true> */
    private array $restarted = [];

    /**
     * @param array<string, array<int, array{format: string, text: string, start: int, legal: bool, restarts: bool, style: string}>> $lists
     * @param array<string, array{list: string, starts: array<int, int>}> $instances
     */
    private function __construct(
        private readonly array $lists,
        private readonly array $instances,
    ) {}

    public static function fromXml(?\DOMElement $xml, Styles $styles): self
    {
        $lists = [];
        $linked = [];
        $instances = [];

        foreach ($xml === null ? [] : Xml::children($xml) as $element) {
            if ($element->localName === 'abstractNum') {
                $id = Xml::value($element, 'abstractNumId');
                $lists[$id] = self::levels($element);
                $linked[$id] = Xml::childValue($element, 'numStyleLink');
            } elseif ($element->localName === 'num') {
                $id = Xml::value($element, 'numId');
                $list = Xml::childValue($element, 'abstractNumId');
                $starts = [];
                $changed = [];

                foreach (Xml::children($element) as $override) {
                    if ($override->localName !== 'lvlOverride') {
                        continue;
                    }

                    $level = (int) Xml::value($override, 'ilvl');
                    $changed += self::levels($override);
                    $start = Xml::childValue($override, 'startOverride');

                    if ($start !== '') {
                        $starts[$level] = (int) $start;
                    }
                }

                // A changed level makes it a list of its own.
                if ($changed !== []) {
                    $lists[$list . '/' . $id] = $changed + ($lists[$list] ?? []);
                    $list .= '/' . $id;
                }

                $instances[$id] = ['list' => $list, 'starts' => $starts];
            }
        }

        // A list may only point to a list style, which holds the real levels.
        foreach ($linked as $id => $style) {
            $target = $style === '' ? '' : Xml::childValue($styles->numbering($style), 'numId');

            if ($lists[$id] === [] && isset($instances[$target])) {
                $lists[$id] = $lists[$instances[$target]['list']] ?? [];
            }
        }

        return new self($lists, $instances);
    }

    /**
     * What the next paragraph depends on, to go on in another request.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return ['counters' => $this->counters, 'restarted' => $this->restarted];
    }

    /**
     * @param array<array-key, mixed> $state
     */
    public function restore(array $state): void
    {
        foreach (is_array($state['counters'] ?? null) ? $state['counters'] : [] as $list => $numbers) {
            foreach (is_array($numbers) ? $numbers : [] as $depth => $number) {
                $this->counters[$list][(int) $depth] = is_int($number) ? $number : 0;
            }
        }

        foreach (array_keys(is_array($state['restarted'] ?? null) ? $state['restarted'] : []) as $level) {
            $this->restarted[$level] = true;
        }
    }

    /**
     * Moves the list one paragraph on.
     *
     * @param string $style Paragraph style: numbered headings find their level by it.
     */
    public function next(?\DOMElement $own, ?\DOMElement $fromStyle, string $style): ?ListPosition
    {
        $instance = Xml::childValue($own, 'numId') ?: Xml::childValue($fromStyle, 'numId');

        // Zero switches the numbering of the style off.
        if (Xml::childValue($own, 'numId') === '0' || ! isset($this->instances[$instance])) {
            return null;
        }

        ['list' => $list, 'starts' => $starts] = $this->instances[$instance];
        $levels = $this->lists[$list] ?? [];
        $depth = $this->depth($own, $fromStyle, $levels, $style);
        $level = $levels[$depth] ?? null;

        if ($level === null) {
            return null;
        }

        if (isset($starts[$depth]) && ! isset($this->restarted["$instance/$depth"])) {
            $this->restarted["$instance/$depth"] = true;
            unset($this->counters[$list][$depth]);
            $level['start'] = $starts[$depth];
        }

        $number = isset($this->counters[$list][$depth]) ? $this->counters[$list][$depth] + 1 : $level['start'];
        $this->counters[$list][$depth] = $number;

        foreach ($levels as $deeper => $settings) {
            if ($deeper > $depth && $settings['restarts']) {
                unset($this->counters[$list][$deeper]);
            }
        }

        if ($level['format'] === 'bullet') {
            return new ListPosition($list, $depth, ListStyle::Bullet, $number, '');
        }

        $label = $this->label($list, $levels, $depth);

        // A level without a number and text only indents the paragraph.
        if ($label === '') {
            return null;
        }

        return new ListPosition($list, $depth, self::drawable($level, $depth), $number, $label);
    }

    /**
     * @param array<int, array{format: string, text: string, start: int, legal: bool, restarts: bool, style: string}> $levels
     */
    private function depth(?\DOMElement $own, ?\DOMElement $fromStyle, array $levels, string $style): int
    {
        $direct = Xml::childValue($own, 'ilvl');

        if ($direct !== '') {
            return (int) $direct;
        }

        foreach ($levels as $depth => $level) {
            if ($style !== '' && $level['style'] === $style) {
                return $depth;
            }
        }

        return (int) Xml::childValue($fromStyle, 'ilvl');
    }

    /**
     * @param array<int, array{format: string, text: string, start: int, legal: bool, restarts: bool, style: string}> $levels
     */
    private function label(string $list, array $levels, int $depth): string
    {
        $legal = $levels[$depth]['legal'];

        return trim((string) preg_replace_callback(
            '/%([1-9])/',
            function (array $match) use ($list, $levels, $legal): string {
                $at = (int) $match[1] - 1;
                $level = $levels[$at] ?? null;

                if ($level === null) {
                    return '';
                }

                return NumberFormat::print($this->counters[$list][$at] ?? $level['start'], $legal ? 'decimal' : $level['format']);
            },
            $levels[$depth]['text'],
        ));
    }

    /**
     * @param array{format: string, text: string, start: int, legal: bool, restarts: bool, style: string} $level
     */
    private static function drawable(array $level, int $depth): ?ListStyle
    {
        $onlyOwnNumber = preg_match('/^[^\p{L}\p{N}%]*%' . ($depth + 1) . '[^\p{L}\p{N}%]*$/u', $level['text']) === 1;

        return $onlyOwnNumber ? self::STYLES[$level['format']] ?? null : null;
    }

    /**
     * @return array<int, array{format: string, text: string, start: int, legal: bool, restarts: bool, style: string}>
     */
    private static function levels(\DOMElement $parent): array
    {
        $levels = [];

        foreach (Xml::children($parent) as $level) {
            if ($level->localName !== 'lvl') {
                continue;
            }

            $start = Xml::childValue($level, 'start');
            $levels[(int) Xml::value($level, 'ilvl')] = [
                'format' => Xml::childValue($level, 'numFmt') ?: 'decimal',
                'text' => Xml::childValue($level, 'lvlText'),
                'start' => $start === '' ? 0 : (int) $start,
                'legal' => Xml::toggle($level, 'isLgl') === true,
                'restarts' => Xml::childValue($level, 'lvlRestart') !== '0',
                'style' => Xml::childValue($level, 'pStyle'),
            ];
        }

        ksort($levels);

        return $levels;
    }
}
