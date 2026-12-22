<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

enum ParagraphKind: string
{
    case Text = 'text';
    case Quote = 'quote';
    case Code = 'code';
}
