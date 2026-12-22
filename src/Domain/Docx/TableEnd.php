<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Block;

defined('ABSPATH') || exit;

/** Closes the rows before it, because two tables may follow each other. */
final class TableEnd implements Block {}
