<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

enum MarkerKind: string
{
    case Bookmark = 'bookmark';
    case Link = 'link';
    case Note = 'note';
    case Image = 'image';
    case Gap = 'gap';

    // Put in place of the ones above once the document is split into pages.
    case Page = 'page';
    case ImageId = 'imageid';
    case ImageUrl = 'imageurl';
    /** Number of a heading inside a page, apart from the text it belongs to. */
    case Number = 'number';
}
