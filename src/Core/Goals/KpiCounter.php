<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\InWorkspace;
use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricRequest;

/**
 * Counts the KPIs that Whity counts (WHIT-1511, design section 48 §4, §7):
 * each night after the workspace's day ends, and again when a person presses
 * Count now.
 *
 * A count covers the running period and the one before it, because an invoice
 * is sometimes entered a few days late; a new KPI is also counted for the
 * periods before, as far as its records go back, so its first day already has
 * a trend. A number that can't be counted now keeps its last value and its
 * date, and the page says so: it never becomes zero.
 *
 * Every workspace is counted in its own context and one KPI's failure stops
 * no other.
 */
final class KpiCounter
{
    /** Periods counted when a KPI is new, the running one included. */
    private const FIRST_PERIODS = 6;

    /** @param \Closure(): DateTimeImmutable $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Kpis $kpis,
        private readonly MetricRegistry $metrics,
        private readonly \Closure $now,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The nightly count, asked every hour: the KPIs of each workspace whose
     * day ended since they were last counted.
     *
     * @return array{counted: int, failed: int}
     */
    public function night(): array
    {
        $counted = 0;
        $failed = 0;
        // @tenant-guard-ignore: finds which workspaces have KPIs to count; each is then counted in its own context
        foreach ($this->db->all("SELECT DISTINCT tenant_id FROM kpis WHERE source = 'counted' AND archived_at IS NULL ORDER BY tenant_id") as $workspace) {
            $tenantId = (int) $workspace['tenant_id'];
            try {
                InWorkspace::run($tenantId, function () use ($tenantId, &$counted, &$failed): void {
                    $ended = (new DateTimeImmutable($this->kpis->today($tenantId)))->modify('-1 day')->format('Y-m-d');
                    foreach ($this->db->all(
                        "SELECT * FROM kpis WHERE tenant_id = :tenant_id AND source = 'counted' AND archived_at IS NULL AND (last_night_on IS NULL OR last_night_on < :ended) ORDER BY id",
                        [':tenant_id' => $tenantId, ':ended' => $ended]
                    ) as $kpi) {
                        $this->count($tenantId, $kpi, $ended, null) ? $counted++ : $failed++;
                        $this->db->run(
                            'UPDATE kpis SET last_night_on = :ended WHERE tenant_id = :tenant_id AND id = :id',
                            [':ended' => $ended, ':tenant_id' => $tenantId, ':id' => (int) $kpi['id']]
                        );
                    }
                });
            } catch (\Throwable $e) {
                $failed++;
                $this->logger?->error('[goals] a workspace\'s KPIs could not be counted', ['tenant_id' => $tenantId, 'error' => $e->getMessage()]);
            }
        }

        return ['counted' => $counted, 'failed' => $failed];
    }

    /**
     * Count now, or a KPI just made.
     *
     * @param array<string, mixed> $kpi its row
     * @return bool false when it can't be counted now
     */
    public function now(int $tenantId, array $kpi, ?int $actor): bool
    {
        return $this->count($tenantId, $kpi, $this->kpis->today($tenantId), $actor);
    }

    /**
     * @param array<string, mixed> $kpi
     * @param string $day the last day to take in: today, or at night the day that just ended
     */
    private function count(int $tenantId, array $kpi, string $day, ?int $actor): bool
    {
        $id = (int) $kpi['id'];
        $ok = true;
        try {
            $metric = $this->metrics->get((string) $kpi['metric_key'], $tenantId);
            if ($metric === null || (DbBool::of($kpi['for_branch']) && $kpi['ou_id'] === null)) {
                throw new \RuntimeException($metric === null ? 'its metric is not available here' : 'its branch was deleted');
            }
            foreach ($this->periods($tenantId, $kpi, $metric, $day) as $period) {
                $this->countPeriod($tenantId, $kpi, $metric, $period, $day, $actor);
            }
        } catch (\Throwable $e) {
            $ok = false;
            $this->logger?->warning('[goals] a KPI could not be counted', ['tenant_id' => $tenantId, 'kpi_id' => $id, 'metric' => $kpi['metric_key'], 'error' => $e->getMessage()]);
        }
        $this->db->run(
            'UPDATE kpis SET last_tried_at = :at, count_failed = :failed WHERE tenant_id = :tenant_id AND id = :id',
            [':at' => ($this->now)()->format('Y-m-d H:i:s'), ':failed' => !$ok, ':tenant_id' => $tenantId, ':id' => $id]
        );

        return $ok;
    }

    /**
     * @param array<string, mixed> $kpi
     * @return list<array{0: string, 1: string}> oldest first
     */
    private function periods(int $tenantId, array $kpi, Metric $metric, string $day): array
    {
        $cadence = (string) $kpi['cadence'];
        $weekStart = $this->kpis->calendar($tenantId)->weekStart;
        $period = KpiPeriods::containing($cadence, $day, $weekStart);
        $periods = [$period];
        if ($metric->countsPast()) {
            $back = $kpi['last_tried_at'] === null ? self::FIRST_PERIODS - 1 : 1;
            for ($i = 0; $i < $back; $i++) {
                $period = KpiPeriods::before($cadence, $period[0], $weekStart);
                $periods[] = $period;
            }
        }

        return array_reverse($periods);
    }

    /**
     * @param array<string, mixed> $kpi
     * @param array{0: string, 1: string} $period
     */
    private function countPeriod(int $tenantId, array $kpi, Metric $metric, array $period, string $day, ?int $actor): void
    {
        [$fromAt, $untilAt] = KpiPeriods::moments($period[0], $period[1], $this->kpis->calendar($tenantId)->zone);
        $value = $metric->value(new MetricRequest(
            $tenantId,
            $period[0],
            $period[1],
            $fromAt,
            $untilAt,
            min($period[1], $day),
            InventoryDb::int($kpi['ou_id']),
            is_string($kpi['currency']) ? $kpi['currency'] : null,
        ));
        if ($value === null) {
            $this->kpis->values()->clear($tenantId, (int) $kpi['id'], $period[0]);

            return;
        }
        if ($value->unit !== $kpi['unit'] || $value->currency !== $kpi['currency']) {
            throw new \RuntimeException('its metric answered in another unit or currency');
        }
        // Still running, unless the period's last day has ended in the workspace.
        $running = $period[1] >= $this->kpis->today($tenantId);
        $this->kpis->values()->record($tenantId, (int) $kpi['id'], $period, $value->amount, KpiValues::COUNTED, $running, $actor, '', $value->otherCurrencies);
    }
}
