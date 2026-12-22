<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

defined('ABSPATH') || exit;

/** Stops a step well before the server would. */
final class Budget
{
    private const SECONDS = 10;
    private const TIME_SHARE = 0.4;
    private const MEMORY_SHARE = 0.7;

    private readonly float $deadline;
    private readonly int $memory;

    public function __construct(float $seconds = self::SECONDS)
    {
        $limit = (int) ini_get('max_execution_time');
        $this->deadline = microtime(true) + ($limit > 0 ? min($seconds, $limit * self::TIME_SHARE) : $seconds);
        $memory = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));
        $used = memory_get_usage(true);
        // A site full of plugins may start close to the limit, a half of the rest is ours anyway.
        $this->memory = $memory > 0 ? (int) max($memory * self::MEMORY_SHARE, $used + ($memory - $used) / 2) : 0;
    }

    public function isSpent(): bool
    {
        return microtime(true) >= $this->deadline
            || ($this->memory > 0 && memory_get_usage(true) >= $this->memory);
    }
}
