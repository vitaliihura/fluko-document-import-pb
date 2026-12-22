<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

final class Paragraph implements Block
{
    public function __construct(
        public readonly string $html,
        public readonly ParagraphKind $kind = ParagraphKind::Text,
    ) {}
}
