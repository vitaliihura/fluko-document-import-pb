<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Extension\PublicHooks;

defined('ABSPATH') || exit;

/** Types of content that can hold a tree of pages. */
final class ContentTypes
{
    /**
     * @return array<string, \WP_Post_Type> Those the user may write and publish.
     */
    public static function available(): array
    {
        $types = get_post_types(['hierarchical' => true, 'show_ui' => true, 'public' => true], 'objects');
        $names = PublicHooks::filter(
            PublicHooks::POST_TYPES,
            array_keys($types),
            static fn(mixed $result): ?array => is_array($result) ? array_values(array_filter($result, is_string(...))) : null,
        );

        return array_filter(
            // Types without pages under pages cannot hold a document, so a callback only removes.
            array_intersect_key($types, array_flip($names)),
            static fn(\WP_Post_Type $type): bool => post_type_supports($type->name, 'editor')
                && current_user_can((string) $type->cap->edit_others_posts)
                && current_user_can((string) $type->cap->publish_posts),
        );
    }

    /** The page exists and may have pages of this type under it. */
    public static function isParent(int $id, string $type): bool
    {
        return $id === 0 || (get_post_type($id) === $type && get_post_status($id) !== 'trash');
    }
}
