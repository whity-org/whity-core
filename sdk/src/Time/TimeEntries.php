<?php

declare(strict_types=1);

namespace Whity\Sdk\Time;

/**
 * The time log, for a plugin (SDK 1.185, WHIT-1466, design section 44 §6). A
 * plugin that knows what people worked on (a code host, a calendar, a
 * ticket system) logs it for them; a report plugin reads it.
 *
 * A host service, resolved from the container:
 *
 *     $time = \Whity\app(\Whity\Sdk\Time\TimeEntries::class);
 *     $entry = $time?->log($profileId, ['work_date' => '2026-12-02', 'minutes' => 90, 'time_code_id' => $codeId, 'note' => 'Menu screens'], 'my-plugin:commit:41a');
 *
 * THE WORKSPACE is the one the call runs in, never an argument. A WRITE logs
 * the acting person's own time, through exactly what `/api/time/entries`
 * does: the person must be in the workspace and hold `time:log`; a day holds
 * at most 24 hours; a closed code takes no new time. `log()` with an
 * `$externalRef` is idempotent: the same reference returns the entry it made
 * before. Refusals throw {@see TimeRejected}.
 *
 * Absent (null from the container) on a host older than 1.185.
 */
interface TimeEntries
{
    /**
     * Logs the acting person's time; billable follows the code unless given.
     *
     * @param array<string, mixed> $data `work_date` (YYYY-MM-DD), `minutes` (1-1440), `time_code_id`, `billable`, `note`
     * @throws TimeRejected
     */
    public function log(int $actingProfileId, array $data, ?string $externalRef = null): TimeEntry;

    /**
     * One person's entries between two days (at most 93), newest first.
     *
     * @return list<TimeEntry>
     * @throws TimeRejected
     */
    public function forPerson(int $profileId, string $from, string $to): array;

    /**
     * The workspace's open time codes, in order: `id`, `code`, `name`,
     * `names` ({en, ar}), `kind` (`general`, `proposal_item`), `billable`.
     *
     * @return list<array<string, mixed>>
     * @throws TimeRejected
     */
    public function codes(): array;
}
