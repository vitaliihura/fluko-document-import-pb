<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Why a file cannot be read. The screen turns these into sentences. */
enum DocumentIssue: string
{
    case Unreadable = 'unreadable';
    case NotDocx = 'not_docx';
    case OldFormat = 'old_format';
    case Encrypted = 'encrypted';
    case TooLarge = 'too_large';
    case Broken = 'broken';
    case Forbidden = 'forbidden';
    /** A text file in an old encoding. */
    case NotUtf8 = 'not_utf8';
    case NoText = 'no_text';
    /** The server stops at the same place again and again. */
    case Stuck = 'stuck';
}
