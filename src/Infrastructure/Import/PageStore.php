<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Import\PageStatus;
use Fluko\DocImport\Domain\Update\SitePage;
use Fluko\DocImport\Extension\PublicHooks;
use Fluko\DocImport\Infrastructure\Builder\Builders;
use Fluko\DocImport\Infrastructure\Builder\PageBuilder;

defined('ABSPATH') || exit;

/** Reads and writes pages. Knows nothing about documents. */
final class PageStore
{
    private const FOOTNOTES = 'footnotes';

    public function __construct(private readonly Builders $builders) {}

    /**
     * A new draft. Its address is reserved right away, so links to it stay
     * right after it is published.
     */
    public function create(string $type, string $title, string $name, int $parent, int $order, int $author): int
    {
        $slug = sanitize_title(PublicHooks::string(PublicHooks::PAGE_SLUG, sanitize_title($name), null, $title));
        $id = wp_insert_post(wp_slash([
            'post_type' => $type,
            'post_status' => 'draft',
            'post_title' => self::title($title),
            'post_name' => wp_unique_post_slug($slug === '' ? 'section' : $slug, 0, 'publish', $type, $parent),
            'post_parent' => $parent,
            'menu_order' => $order,
            'post_author' => $author,
        ]), true);

        return is_wp_error($id) ? self::fail($id) : $id;
    }

    /**
     * @param string|null                              $title Null keeps the title.
     * @param list<array{id: string, content: string}> $notes
     * @param PageBuilder|null                         $builder The page opens in it, null leaves the page to WordPress.
     */
    public function write(int $id, ?string $title, string $content, array $notes, ?PageBuilder $builder = null): void
    {
        $result = wp_update_post(wp_slash(($title === null ? [] : ['post_title' => self::title($title)]) + [
            'ID' => $id,
            // The file comes from outside, so it gets no more rights than a visitor's text.
            'post_content' => wp_kses_post($content),
        ]), true);

        if (is_wp_error($result)) {
            self::fail($result);
        }

        $notes = array_map(static fn(array $note): array => ['content' => wp_kses_post($note['content']), 'id' => $note['id']], $notes);
        $this->setFootnotes($id, $notes === [] ? '' : (string) wp_json_encode($notes));

        if ($builder === null) {
            // Visitors would still see what was made in a builder.
            $this->builders->restore($id, []);
        } else {
            ($builder->save)($id, (string) get_post($id)?->post_content);
        }
    }

    /** Another plugin or a person may have changed the status already, that stays. */
    public function open(int $id, PageStatus $status): void
    {
        if (get_post_status($id) === PageStatus::Draft->value) {
            self::updateAsIs(['ID' => $id, 'post_status' => $status->value]);
        }
    }

    /** The text stays, a page that has the title already is not touched. */
    public function rename(int $id, string $title): void
    {
        if (self::title($title) !== get_post($id)?->post_title) {
            self::updateAsIs(['ID' => $id, 'post_title' => self::title($title)]);
        }
    }

    public function move(int $id, int $parent, int $order): void
    {
        global $wpdb;

        $post = get_post($id);

        if ($post === null || ($post->post_parent === $parent && $post->menu_order === $order)) {
            return;
        }

        if ($post->post_parent !== $parent) {
            self::updateAsIs(['ID' => $id, 'post_parent' => $parent, 'menu_order' => $order]);

            return;
        }

        // A new order alone is not a change of the page, its date stays.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cache is cleaned below.
        $wpdb->update($wpdb->posts, ['menu_order' => $order], ['ID' => $id]);
        clean_post_cache($id);
    }

    public function exists(int $id): bool
    {
        $post = $id > 0 ? get_post($id) : null;

        return $post !== null && $post->post_type !== 'revision' && $post->post_status !== 'trash';
    }

    public function parent(int $id): int
    {
        return get_post($id)->post_parent ?? 0;
    }

    public function order(int $id): int
    {
        return get_post($id)->menu_order ?? 0;
    }

    /**
     * What an update is going to replace.
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $id): array
    {
        $post = get_post($id);

        return $post === null ? [] : [
            'title' => $post->post_title,
            'name' => $post->post_name,
            'content' => $post->post_content,
            'parent' => $post->post_parent,
            'order' => $post->menu_order,
            'footnotes' => $this->footnotes($id),
            'builder' => $this->builders->data($id),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function restore(int $id, array $snapshot): void
    {
        $value = static fn(string $key): string => is_scalar($snapshot[$key] ?? null) ? (string) $snapshot[$key] : '';
        self::updateAsIs([
            'ID' => $id,
            'post_title' => $value('title'),
            'post_name' => $value('name'),
            'post_content' => $value('content'),
            'post_parent' => (int) $value('parent'),
            'menu_order' => (int) $value('order'),
        ]);
        $this->setFootnotes($id, $value('footnotes'));
        $this->builders->restore($id, is_array($snapshot['builder'] ?? null) ? $snapshot['builder'] : []);
    }

    /** The page as it is now, null when it is deleted or in the trash. */
    public function current(int $id): ?SitePage
    {
        return $this->exists($id) ? new SitePage((string) get_post($id)?->post_title, $this->hash($id)) : null;
    }

    /** The text as WordPress stored it: filters may change it on the way in. */
    public function hash(int $id): string
    {
        return $this->hashOf($this->snapshot($id));
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function hashOf(array $snapshot): string
    {
        if ($snapshot === []) {
            return '';
        }

        // A builder writes its own copy of the text for WordPress.
        $built = $this->builders->text(is_array($snapshot['builder'] ?? null) ? $snapshot['builder'] : []);

        return md5(serialize($built === null ? [$snapshot['content'] ?? '', $snapshot['footnotes'] ?? ''] : [$built]));
    }

    /** The text together with the title. */
    public function fullHash(int $id): string
    {
        return md5(get_post($id)?->post_title . "\0" . $this->hash($id));
    }

    /**
     * Text of the notes under the page.
     *
     * @return list<string>
     */
    public function notes(int $id): array
    {
        $notes = json_decode($this->footnotes($id), true);

        return array_values(array_filter(array_column(is_array($notes) ? $notes : [], 'content'), is_string(...)));
    }

    public function address(int $id): string
    {
        // The last argument asks for the address a draft will have.
        $address = get_post_type($id) === 'page' ? get_page_link($id, false, true) : get_post_permalink($id, false, true);

        return is_string($address) ? $address : '';
    }

    public function hasChildren(int $id): bool
    {
        return $this->children($id, 1) !== [];
    }

    /**
     * True when the page has children that are not in the given set.
     *
     * @param array<int, true> $known
     */
    public function otherChildren(int $id, array $known): bool
    {
        return array_diff_key(array_fill_keys($this->children($id, -1), true), $known) !== [];
    }

    /**
     * @return list<int>
     */
    private function children(int $id, int $limit): array
    {
        return array_values(array_map(intval(...), get_posts([
            'post_type' => (string) get_post_type($id),
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'post_parent' => $id,
            'numberposts' => $limit,
            'fields' => 'ids',
            // Polylang would leave out pages in other languages.
            'lang' => '',
        ])));
    }

    /** The footnotes block works only for types that keep its data. */
    public function hasFootnotes(int $id): bool
    {
        return registered_meta_key_exists('post', self::FOOTNOTES, (string) get_post_type($id));
    }

    private function footnotes(int $id): string
    {
        $footnotes = get_post_meta($id, self::FOOTNOTES, true);

        return is_string($footnotes) ? $footnotes : '';
    }

    private function setFootnotes(int $id, string $footnotes): void
    {
        if ($footnotes === '') {
            delete_metadata('post', max(0, $id), self::FOOTNOTES);
        } else {
            update_post_meta($id, self::FOOTNOTES, wp_slash($footnotes));
        }
    }

    /** Themes print a title as it is, so "The <br> tag" would become a tag. */
    private static function title(string $title): string
    {
        return str_replace('<', '&lt;', $title);
    }

    /**
     * What is on the site already goes back unchanged: cleaning it again for
     * a user with fewer rights could remove something.
     *
     * @param array{ID: int, post_title?: string, post_status?: string, post_name?: string, post_content?: string, post_parent?: int, menu_order?: int} $post
     */
    private static function updateAsIs(array $post): void
    {
        $isFiltered = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
        kses_remove_filters();

        try {
            $result = wp_update_post(wp_slash($post), true);
        } finally {
            if ($isFiltered) {
                kses_init_filters();
            }
        }

        if (is_wp_error($result)) {
            self::fail($result);
        }
    }

    private static function fail(\WP_Error $error): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log, never to a page.
        throw new \RuntimeException('A page could not be saved: ' . $error->get_error_message());
    }
}
