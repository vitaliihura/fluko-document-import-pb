<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Builder;

defined('ABSPATH') || exit;

/**
 * Blocks of a page as widgets of Elementor. Headings and pictures get widgets
 * of their own, the text between them stays together, so it is as easy to
 * edit as in a document.
 */
final class ElementorElements
{
    private int $count = 0;

    private function __construct(private readonly int $pageId) {}

    /**
     * @param array<array-key, array<string, mixed>> $blocks From parse_blocks().
     *
     * @return list<array<string, mixed>>
     */
    public static function from(array $blocks, int $pageId, bool $hasContainers): array
    {
        $elements = new self($pageId);
        $widgets = $elements->widgets($blocks);

        if ($widgets === []) {
            return [];
        }

        return $hasContainers
            ? [$elements->element('container', [], $widgets)]
            : [$elements->element('section', [], [$elements->element('column', ['_column_size' => 100], $widgets)])];
    }

    /**
     * @param array<array-key, array<string, mixed>> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function widgets(array $blocks): array
    {
        $widgets = [];
        $text = '';

        foreach ($blocks as $block) {
            $html = self::html($block);
            $widget = match ($block['blockName'] ?? null) {
                'core/heading' => $this->heading($html),
                'core/image' => $this->image($block, $html),
                default => null,
            };

            if ($widget === null) {
                $text .= $html === '' ? '' : $html . "\n";

                continue;
            }

            if ($text !== '') {
                $widgets[] = $this->widget('text-editor', ['editor' => trim($text)]);
                $text = '';
            }

            $widgets[] = $widget;
        }

        if ($text !== '') {
            $widgets[] = $this->widget('text-editor', ['editor' => trim($text)]);
        }

        return $widgets;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function heading(string $html): ?array
    {
        if (preg_match('~^<(h[1-6])([^>]*)>(.*)</\1>$~su', $html, $match) !== 1) {
            return null;
        }

        return $this->widget('heading', ['title' => $match[3], 'header_size' => $match[1]] + self::anchor($match[2]));
    }

    /**
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>|null
     */
    private function image(array $block, string $html): ?array
    {
        $id = is_array($block['attrs'] ?? null) ? ($block['attrs']['id'] ?? null) : null;

        if (! is_int($id) || preg_match('~^<figure([^>]*)>.*?<img[^>]* src="([^"]*)"~su', $html, $match) !== 1) {
            return null;
        }

        $caption = preg_match('~<figcaption[^>]*>(.*)</figcaption>~su', $html, $found) === 1 ? $found[1] : '';

        return $this->widget('image', [
            'image' => ['id' => $id, 'url' => html_entity_decode($match[2], ENT_QUOTES)],
            'image_size' => 'large',
        ] + ($caption === '' ? [] : ['caption_source' => 'custom', 'caption' => $caption]) + self::anchor($match[1]));
    }

    /**
     * Links inside of the document lead to these places.
     *
     * @return array<string, string>
     */
    private static function anchor(string $attributes): array
    {
        return preg_match('~ id="([^"]+)"~u', $attributes, $match) === 1 ? ['_element_id' => $match[1]] : [];
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function widget(string $type, array $settings): array
    {
        return ['widgetType' => $type] + $this->element('widget', $settings, []);
    }

    /**
     * @param array<string, mixed>       $settings
     * @param list<array<string, mixed>> $elements
     *
     * @return array<string, mixed>
     */
    private function element(string $type, array $settings, array $elements): array
    {
        // The same page gives the same numbers, so nothing changes without a reason.
        return [
            'id' => substr(md5($this->pageId . ':' . $this->count++), 0, 7),
            'elType' => $type,
            'isInner' => false,
            'settings' => $settings,
            'elements' => $elements,
        ];
    }

    /**
     * The block without the comments of the block editor.
     *
     * @param array<string, mixed> $block
     */
    private static function html(array $block): string
    {
        $html = trim((string) preg_replace('~<!-- /?wp:.*?-->\n?~su', '', serialize_block($block)));

        // The styles of blocks may be missing on a page of a builder, a wide table still has to scroll.
        return ($block['blockName'] ?? null) === 'core/table'
            ? (string) preg_replace('~^<figure~', '<figure style="margin:0 0 1em;overflow-x:auto"', $html)
            : $html;
    }
}
