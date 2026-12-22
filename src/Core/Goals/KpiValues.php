<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\InventoryDb;

/**
 * The values of a KPI, one current row for each period (WHIT-1511, design
 * section 48 §4.2). A correction adds a row that names the one it replaces,
 * so the history says what the number was before, who changed it and when.
 * The one exception is the count of a period that was still running: that row
 * moves on until the period is over, or the history would be a daily log.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class KpiValues
{
    public const COUNTED = 'counted';
    public const TYPED = 'typed';
    public const SENT = 'sent';

    /** @param \Closure(): \DateTimeImmutable $now UTC now */
    public function __construct(private readonly InventoryDb $db, private readonly \Closure $now)
    {
    }

    /**
     * Keeps the number for a period.
     *
     * @param array{0: string, 1: string} $period
     * @param list<string> $otherCurrencies
     */
    public function record(int $tenantId, int $kpiId, array $period, int $amount, string $source, bool $running, ?int $author = null, string $note = '', array $otherCurrencies = []): void
    {
        $this->db->transaction(function () use ($tenantId, $kpiId, $period, $amount, $source, $running, $author, $note, $otherCurrencies): void {
            $current = $this->lockedCurrent($tenantId, $kpiId, $period[0]);
            $stamp = ($this->now)()->format('Y-m-d H:i:s');
            $others = substr(implode(',', $otherCurrencies), 0, 200);
            // Counting the same number again only moves its date on; a person who types it again is heard.
            $same = $current !== null && (int) $current['amount'] === $amount && (string) $current['source'] === $source
                && ($source === self::COUNTED || ((string) $current['note'] === $note && InventoryDb::int($current['author_profile_id']) === $author));
            $moving = $current !== null && $source === self::COUNTED && $current['source'] === self::COUNTED && DbBool::of($current['while_running']);
            if ($current !== null && ($same || $moving)) {
                $this->db->run(
                    'UPDATE kpi_values SET amount = :amount, while_running = :running, other_currencies = :others, author_profile_id = :author, recorded_at = :at
                      WHERE tenant_id = :tenant_id AND id = :id',
                    [':amount' => $amount, ':running' => $running, ':others' => $others, ':author' => $author, ':at' => $stamp, ':tenant_id' => $tenantId, ':id' => (int) $current['id']]
                );

                return;
            }
            if ($current !== null) {
                $this->retire($tenantId, (int) $current['id'], $stamp);
            }
            $this->db->insert(
                'INSERT INTO kpi_values (tenant_id, kpi_id, period_from, period_to, amount, source, while_running, other_currencies, note, author_profile_id, replaces_id, recorded_at)
                 VALUES (:tenant_id, :kpi_id, :from, :to, :amount, :source, :running, :others, :note, :author, :replaces, :at)',
                [
                    ':tenant_id' => $tenantId, ':kpi_id' => $kpiId, ':from' => $period[0], ':to' => $period[1], ':amount' => $amount,
                    ':source' => $source, ':running' => $running, ':others' => $others, ':note' => $note, ':author' => $author,
                    ':replaces' => $current === null ? null : (int) $current['id'], ':at' => $stamp,
                ]
            );
        });
    }

    /** There is nothing to count in a period any more (its deals were reopened): its number leaves the page and stays in the history. */
    public function clear(int $tenantId, int $kpiId, string $from): void
    {
        $this->db->transaction(function () use ($tenantId, $kpiId, $from): void {
            $current = $this->lockedCurrent($tenantId, $kpiId, $from);
            if ($current !== null) {
                $this->retire($tenantId, (int) $current['id'], ($this->now)()->format('Y-m-d H:i:s'));
            }
        });
    }

    /**
     * The current values of some KPIs from a day on, newest period first.
     *
     * @param list<int> $kpiIds
     * @return array<int, list<array<string, mixed>>> by KPI
     */
    public function current(int $tenantId, array $kpiIds, string $since): array
    {
        if ($kpiIds === []) {
            return [];
        }
        $out = [];
        foreach (\Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $this->db->all(
            'SELECT v.*, p.display_name AS author_name FROM kpi_values v LEFT JOIN profiles p ON p.id = v.author_profile_id
              WHERE v.tenant_id = :tenant_id AND v.replaced_at IS NULL AND v.period_from >= :since
                AND v.kpi_id IN (' . implode(', ', array_map('intval', $kpiIds)) . ')
              ORDER BY v.period_from DESC',
            [':tenant_id' => $tenantId, ':since' => $since]
        ), $tenantId, ['author_name' => 'author_profile_id']) as $row) {
            $out[(int) $row['kpi_id']][] = $row;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> every value ever kept, replaced ones included, newest first */
    public function history(int $tenantId, int $kpiId, int $limit = 200): array
    {
        return \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $this->db->all(
            'SELECT v.*, p.display_name AS author_name FROM kpi_values v LEFT JOIN profiles p ON p.id = v.author_profile_id
              WHERE v.tenant_id = :tenant_id AND v.kpi_id = :kpi_id
              ORDER BY v.period_from DESC, v.id DESC LIMIT ' . max(1, min(500, $limit)),
            [':tenant_id' => $tenantId, ':kpi_id' => $kpiId]
        ), $tenantId, ['author_name' => 'author_profile_id']);
    }

    /** @return array<string, mixed>|null */
    private function lockedCurrent(int $tenantId, int $kpiId, string $from): ?array
    {
        if ($this->db->isPostgres()) {
            // One writer for a KPI at a time: the nightly count and a person's Count now can meet.
            $this->db->run('SELECT id FROM kpis WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE', [':tenant_id' => $tenantId, ':id' => $kpiId]);
        }

        return $this->db->one(
            'SELECT * FROM kpi_values WHERE tenant_id = :tenant_id AND kpi_id = :kpi_id AND period_from = :from AND replaced_at IS NULL',
            [':tenant_id' => $tenantId, ':kpi_id' => $kpiId, ':from' => $from]
        );
    }

    private function retire(int $tenantId, int $id, string $at): void
    {
        $this->db->run('UPDATE kpi_values SET replaced_at = :at WHERE tenant_id = :tenant_id AND id = :id', [':at' => $at, ':tenant_id' => $tenantId, ':id' => $id]);
    }
}
