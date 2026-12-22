<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Builder;

use Fluko\DocImport\Extension\PublicHooks;

defined('ABSPATH') || exit;

/** Page builders the pages can be made for: Elementor and those added by other plugins. */
final class Builders
{
    /** @var array<string, PageBuilder>|null */
    private ?array $all = null;

    /**
     * Those that work on this site and with this type of content.
     *
     * @return array<string, PageBuilder>
     */
    public function available(string $type): array
    {
        return array_filter(
            $this->all(),
            static fn(PageBuilder $builder): bool => $builder->isActive && ($builder->id !== Elementor::ID || post_type_supports($type, Elementor::ID)),
        );
    }

    public function find(string $id): ?PageBuilder
    {
        $builder = $this->all()[$id] ?? null;

        return $builder?->isActive === true ? $builder : null;
    }

    /**
     * The page in the format of its builder.
     *
     * @return array<string, mixed> Empty for a page without one.
     */
    public function data(int $pageId): array
    {
        $data = [];

        foreach ($this->all() as $builder) {
            if (! self::isBuilt($pageId, $builder)) {
                continue;
            }

            foreach ($builder->meta as $key) {
                if (metadata_exists('post', $pageId, $key)) {
                    $data[$key] = get_post_meta($pageId, $key, true);
                }
            }
        }

        return $data;
    }

    /**
     * What tells that the page was changed in its builder.
     *
     * @param array<array-key, mixed> $data
     */
    public function text(array $data): mixed
    {
        foreach ($this->all() as $builder) {
            if (isset($data[$builder->meta[0]])) {
                return $data[$builder->meta[0]];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $data Of the page before, empty to leave the page to WordPress.
     */
    public function restore(int $pageId, array $data): void
    {
        foreach ($this->all() as $builder) {
            if (! self::isBuilt($pageId, $builder) && ! isset($data[$builder->meta[0]])) {
                continue;
            }

            foreach ($builder->meta as $key) {
                if (array_key_exists($key, $data)) {
                    update_post_meta($pageId, $key, wp_slash($data[$key]));
                } else {
                    delete_metadata('post', max(0, $pageId), $key);
                }
            }

            ($builder->refresh)($pageId);
        }
    }

    private static function isBuilt(int $pageId, PageBuilder $builder): bool
    {
        return ! in_array(get_post_meta($pageId, $builder->meta[0], true), ['', '[]', [], null], true);
    }

    /**
     * @return array<string, PageBuilder>
     */
    private function all(): array
    {
        return $this->all ??= [Elementor::ID => Elementor::builder()] + PublicHooks::filter(PublicHooks::PAGE_BUILDERS, [], self::accept(...));
    }

    /**
     * @return array<string, PageBuilder>|null
     */
    private static function accept(mixed $result): ?array
    {
        if (! is_array($result)) {
            return null;
        }

        $builders = [];

        foreach ($result as $id => $builder) {
            $id = sanitize_key((string) $id);
            $label = is_array($builder) ? ($builder['label'] ?? null) : null;
            $save = is_array($builder) ? ($builder['save'] ?? null) : null;
            $refresh = is_array($builder) ? ($builder['refresh'] ?? null) : null;
            $meta = array_values(array_filter(is_array($builder) ? (array) ($builder['meta'] ?? []) : [], static fn(mixed $key): bool => is_string($key) && $key !== ''));

            if ($id === '' || ! is_string($label) || $label === '' || ! is_callable($save) || $meta === []) {
                return null;
            }

            $builders[$id] = new PageBuilder(
                $id,
                $label,
                $meta,
                static function (int $pageId, string $content) use ($save): void {
                    $save($pageId, $content);
                },
                static function (int $pageId) use ($refresh): void {
                    is_callable($refresh) && $refresh($pageId);
                },
            );
        }

        return $builders;
    }
}
