<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

defined('ABSPATH') || exit;

enum ItemState: string
{
    case Waiting = 'waiting';
    /** A page has its address, a picture its file; the rest is still to do. */
    case Created = 'created';
    /** A new page has its text and waits for the others to get its status. */
    case Written = 'written';
    case Done = 'done';
    /** A picture that could not be saved, or a page that undo left alone. */
    case Skipped = 'skipped';
    case Undone = 'undone';
}
