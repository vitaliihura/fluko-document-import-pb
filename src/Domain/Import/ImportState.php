<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Import;

defined('ABSPATH') || exit;

enum ImportState: string
{
    /** The file is uploaded, but not read to the end. */
    case Reading = 'reading';
    /** The file is read, nothing is created yet. */
    case Preview = 'preview';
    case Running = 'running';
    /** Stopped by an error, can go on or be undone. */
    case Failed = 'failed';
    case Done = 'done';
    case Undoing = 'undoing';
    case Undone = 'undone';

    public function canUndo(): bool
    {
        return in_array($this, [self::Running, self::Failed, self::Done, self::Undoing], true);
    }
}
