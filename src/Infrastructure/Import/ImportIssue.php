<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/** Why an import cannot go on. The screen turns these into sentences. */
enum ImportIssue: string
{
    case NotFound = 'not_found';
    case AlreadyStarted = 'already_started';
    case PageFailed = 'page_failed';
    case NotLast = 'not_last';
    case CannotUndo = 'cannot_undo';
    /** The document has an import that is still running, stopped or half undone. */
    case Unfinished = 'unfinished';
    /** The page builder of the document is turned off. */
    case NoBuilder = 'no_builder';
    case BadLink = 'bad_link';
    case LinkClosed = 'link_closed';
    case LinkMissing = 'link_missing';
    case LinkFailed = 'link_failed';
    /** Who turned the checks of a link on is not an administrator any more. */
    case NoUser = 'no_user';
}
