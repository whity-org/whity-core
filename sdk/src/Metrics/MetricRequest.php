<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * What core asks a {@see Metric} to count (SDK 1.221, WHIT-1511).
 *
 * - `workspaceId`: count this workspace and no other; core sets the same
 *   workspace as the call's.
 * - `from`, `to`: the period's first and last day, `Y-m-d`, both included, in
 *   the workspace's time zone.
 * - `fromAt`, `untilAt`: the same period as two UTC moments, from included,
 *   until not.
 * - `asOf`: the day to look at for a number that is true on a day (what is
 *   overdue): the period's last day, or today while it is still running.
 * - `branchId`: only this branch, or null for the whole workspace.
 * - `currency`: for a money metric, the KPI's currency. Count amounts in this
 *   currency only, and name the others in the answer; never add them up.
 *
 * Since SDK 1.223 (#2863):
 *
 * - `ouId`: for a {@see CountsByOu} metric, the unit the KPI is about, or null.
 * - `ouIds`: that unit and every unit beneath it, in this workspace. Empty
 *   when `ouId` is null. Count what belongs to any of them.
 * - `periodId`, `periodKey`: for the {@see Metric::PERIOD} cadence, the
 *   calendar period being counted (`from` and `to` are its days). The key is
 *   the one a plugin gave when it synced the calendar through
 *   {@see PeriodCalendars}, and null for a period made in the settings.
 */
final class MetricRequest
{
    /**
     * @param list<int> $ouIds
     */
    public function __construct(
        public readonly int $workspaceId,
        public readonly string $from,
        public readonly string $to,
        public readonly \DateTimeImmutable $fromAt,
        public readonly \DateTimeImmutable $untilAt,
        public readonly string $asOf,
        public readonly ?int $branchId = null,
        public readonly ?string $currency = null,
        public readonly ?int $ouId = null,
        public readonly array $ouIds = [],
        public readonly ?int $periodId = null,
        public readonly ?string $periodKey = null,
    ) {
    }
}
