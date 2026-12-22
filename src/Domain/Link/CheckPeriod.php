<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Link;

defined('ABSPATH') || exit;

/** How often the file behind a link is checked. */
enum CheckPeriod: string
{
    case Never = 'never';
    case Hourly = 'hourly';
    case Daily = 'daily';
    case Weekly = 'weekly';

    public function seconds(): int
    {
        return match ($this) {
            self::Never => 0,
            self::Hourly => 3600,
            self::Daily => 86400,
            self::Weekly => 604800,
        };
    }
}
