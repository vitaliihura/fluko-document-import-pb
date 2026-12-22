<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

defined('ABSPATH') || exit;

enum ItemKind: string
{
    case Page = 'page';
    case Image = 'image';
}
