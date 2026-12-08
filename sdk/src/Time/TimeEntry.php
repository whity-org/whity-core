<?php

declare(strict_types=1);

namespace Whity\Sdk\Time;

/**
 * One logged stretch of work (SDK 1.185, WHIT-1466, design section 44 §6):
 * a person's `minutes` on `workDate` (YYYY-MM-DD) against a time code.
 * `billable` is what counts towards the hourly rate. `runningSince` is set
 * while a timer runs (UTC, `YYYY-MM-DD HH:MM:SS`); `locked` once the month
 * fed an approved hourly rate.
 */
final class TimeEntry
{
    public function __construct(
        public readonly int $id,
        public readonly int $profileId,
        public readonly string $workDate,
        public readonly int $minutes,
        public readonly int $timeCodeId,
        public readonly string $code,
        public readonly bool $billable,
        public readonly string $note,
        public readonly string $source,
        public readonly ?string $runningSince,
        public readonly bool $locked,
        public readonly ?string $externalRef,
    ) {
    }

    /** @param array<string, mixed> $data the API's `TimeEntry` */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): int => is_int($data[$key] ?? null) ? $data[$key] : 0;
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

        return new self(
            id: $int('id'),
            profileId: $int('profile_id'),
            workDate: $text('work_date') ?? '',
            minutes: $int('minutes'),
            timeCodeId: $int('time_code_id'),
            code: $text('code') ?? '',
            billable: ($data['billable'] ?? false) === true,
            note: $text('note') ?? '',
            source: $text('source') ?? 'manual',
            runningSince: $text('running_since'),
            locked: ($data['locked'] ?? false) === true,
            externalRef: $text('external_ref'),
        );
    }
}
