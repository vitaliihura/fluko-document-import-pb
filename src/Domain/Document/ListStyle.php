<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** Numbering a browser draws the same way as Word. */
enum ListStyle: string
{
    case Bullet = 'disc';
    case Decimal = 'decimal';
    case LowerLetter = 'lower-alpha';
    case UpperLetter = 'upper-alpha';
    case LowerRoman = 'lower-roman';
    case UpperRoman = 'upper-roman';
}
