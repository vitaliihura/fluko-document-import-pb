<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Builder;

defined('ABSPATH') || exit;

/** Saves a page the way the editor of Elementor does. */
final class Elementor
{
    public const ID = 'elementor';

    public static function builder(): PageBuilder
    {
        return new PageBuilder(
            self::ID,
            'Elementor',
            ['_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_page_settings'],
            self::save(...),
            self::refresh(...),
            did_action('elementor/loaded') > 0 && class_exists(\Elementor\Plugin::class),
        );
    }

    private static function save(int $pageId, string $content): void
    {
        if (! class_exists(\Elementor\Plugin::class)) {
            throw new \RuntimeException('Elementor is turned off.');
        }

        $plugin = \Elementor\Plugin::$instance;
        $document = $plugin->documents->get($pageId, false);

        if (! $document) {
            throw new \RuntimeException('Elementor does not know this page.');
        }

        $document->set_is_built_with_elementor(true);
        // Sites that began before containers may still have them turned off.
        $elements = ElementorElements::from(parse_blocks($content), $pageId, $plugin->experiments->is_feature_active('container'));

        if ($document->save(['elements' => $elements]) === false) {
            throw new \RuntimeException('Elementor did not save the page.');
        }

        self::refresh($pageId);
    }

    private static function refresh(int $pageId): void
    {
        foreach (['_elementor_css', '_elementor_element_cache', '_elementor_page_assets'] as $key) {
            delete_metadata('post', max(0, $pageId), $key);
        }
    }
}
