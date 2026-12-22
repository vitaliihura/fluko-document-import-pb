<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** A link or a field that is open while its content is being read. */
final class InlineFrame
{
    public string $instruction = '';

    public string $html = '';

    /** Word keeps the instruction first and the visible result after it. */
    public bool $showsResult;

    public bool $isSkipped = false;

    public function __construct(public readonly bool $isField)
    {
        $this->showsResult = ! $isField;
    }
}
