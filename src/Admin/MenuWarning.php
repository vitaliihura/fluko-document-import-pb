<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Infrastructure\Import\MenuCheck;

defined('ABSPATH') || exit;

/** Tells before publishing that a menu can fill up with the pages of a document. */
final class MenuWarning
{
    public static function render(bool $isHidden = false): void
    {
        if (! MenuCheck::listsPages()) {
            return;
        }
        ?>
        <div class="fluko-admin__message fluko-admin__message--warning" data-docimport-menu <?php echo $isHidden ? 'hidden' : ''; ?>>
            <p>
                <?php esc_html_e('The menu of this site can list new pages by itself. After publishing, the pages of this document may appear in it.', 'fluko-document-import'); ?>
                <a href="<?php echo esc_url(MenuCheck::editUrl()); ?>"><?php esc_html_e('Check the menu', 'fluko-document-import'); ?></a>
            </p>
        </div>
        <?php
    }
}
