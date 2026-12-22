<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

defined('ABSPATH') || exit;

/** What new pages become when the texts of all of them are ready. */
enum PageStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Private = 'private';
    case Published = 'publish';
}
