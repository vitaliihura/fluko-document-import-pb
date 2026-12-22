<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Link;

defined('ABSPATH') || exit;

/** What to do when the file behind a link has changed. */
enum WatchMode: string
{
    case UpdateAndTell = 'update_tell';
    case Update = 'update';
    /** The new version waits in the preview. */
    case Tell = 'tell';
}
