<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Link;

defined('ABSPATH') || exit;

/** The link a document is updated from and what is known about the last check. */
final class DocumentLink
{
    /**
     * @param int    $userId    Who turned the checks on: the work is done with the rights of this user.
     * @param string $applied   Mark of the file the pages were made from.
     * @param string $seen      Mark of the last file a check has dealt with.
     * @param int    $checkedAt Unix time, 0 before the first check.
     * @param string $issue     Why the last check failed, empty when it did not.
     * @param int    $failures  Failed checks in a row.
     * @param int    $importId  Import a check has begun and not finished.
     */
    public function __construct(
        public readonly string $url,
        public readonly int $userId,
        public readonly CheckPeriod $period = CheckPeriod::Never,
        public readonly WatchMode $mode = WatchMode::UpdateAndTell,
        public readonly string $applied = '',
        public readonly string $seen = '',
        public readonly int $checkedAt = 0,
        public readonly string $issue = '',
        public readonly int $failures = 0,
        public readonly int $importId = 0,
    ) {}

    /**
     * @param array<string, mixed> $changes By the name of a property.
     */
    public function with(array $changes): self
    {
        return self::fromArray($changes + $this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['period' => $this->period->value, 'mode' => $this->mode->value] + get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $string = static fn(string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';
        $int = static fn(string $key): int => is_int($data[$key] ?? null) ? $data[$key] : 0;

        return new self(
            $string('url'),
            $int('userId'),
            CheckPeriod::tryFrom($string('period')) ?? CheckPeriod::Never,
            WatchMode::tryFrom($string('mode')) ?? WatchMode::UpdateAndTell,
            $string('applied'),
            $string('seen'),
            $int('checkedAt'),
            $string('issue'),
            $int('failures'),
            $int('importId'),
        );
    }
}
