<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Update;

defined('ABSPATH') || exit;

/** What the update does with a page. */
enum Change: string
{
    /** No page yet, or it was deleted on the site. */
    case Added = 'added';
    /** Changed only in the file. */
    case Updated = 'updated';
    /** Only the order and the number may be new. */
    case Same = 'same';
    /** Changed only on the site, the text stays. */
    case Kept = 'kept';
    /** Changed in both places, the text stays unless the user takes the one from the file. */
    case Conflict = 'conflict';
    /** A conflict solved in favour of the file. */
    case Replaced = 'replaced';

    public function keepsText(): bool
    {
        return $this === self::Kept || $this === self::Conflict;
    }
}
