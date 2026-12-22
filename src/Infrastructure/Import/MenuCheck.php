<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/** Finds out whether published pages can appear in the menu of the site by themselves. */
final class MenuCheck
{
    public static function listsPages(): bool
    {
        $options = get_option('nav_menu_options');

        if (is_array($options) && ! empty($options['auto_add'])) {
            return true;
        }

        return wp_is_block_theme() ? self::blockMenu() : self::classicMenu();
    }

    public static function editUrl(): string
    {
        return admin_url(wp_is_block_theme() ? 'site-editor.php?p=%2Fnavigation' : 'nav-menus.php');
    }

    /** Block themes start with a list of all pages, also before the first menu is saved. */
    private static function blockMenu(): bool
    {
        $menus = get_posts(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => 50]);

        foreach ($menus as $menu) {
            // A list of one branch does not grow with the rest of the site.
            if (preg_match('/<!-- wp:page-list (?!\{[^}]*"parentPageID":[1-9])/', $menu->post_content) === 1) {
                return true;
            }
        }

        return $menus === [];
    }

    /** WordPress shows all pages in place of a menu nobody has chosen. */
    private static function classicMenu(): bool
    {
        foreach (array_keys(get_registered_nav_menus()) as $location) {
            if (! has_nav_menu((string) $location)) {
                return true;
            }
        }

        return false;
    }
}
