<?php

declare(strict_types=1);

namespace Whity\Core\TimeLog;

use Whity\Core\Db\DbBool;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\DatedReportSource;
use Whity\Core\Report\ReportColumn;

/**
 * Logged time as a report (WHIT-1484, design section 44 §6): a person's own,
 * or everyone's with `time:read:all`.
 *
 * @i18n-keys admin
 *   report.time.title = Logged time
 *   report.time.day = Day
 *   report.time.person = Person
 *   report.time.code = Time code
 *   report.time.customer = Customer
 *   report.time.hours = Hours
 *   report.time.billable = Billable
 *   report.time.note = Note
 */
final class TimeEntriesReportSource extends DatedReportSource
{
    public const KEY = 'time_entries';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(string $language): string
    {
        return $this->t('report.time.title', 'Logged time');
    }

    public function columns(string $language): array
    {
        return [
            ReportColumn::date('day', $this->t('report.time.day', 'Day')),
            ReportColumn::text('person', $this->t('report.time.person', 'Person')),
            ReportColumn::text('code', $this->t('report.time.code', 'Time code')),
            ReportColumn::text('customer', $this->t('report.time.customer', 'Customer')),
            ReportColumn::number('hours', $this->t('report.time.hours', 'Hours')),
            ReportColumn::boolean('billable', $this->t('report.time.billable', 'Billable')),
            ReportColumn::text('note', $this->t('report.time.note', 'Note')),
        ];
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        return array_map(static fn (array $r): array => [
            'day' => substr((string) $r['work_date'], 0, 10), 'person' => (string) ($r['person'] ?? ''), 'code' => (string) $r['code_name'],
            'customer' => (string) ($r['customer'] ?? ''), 'hours' => self::hours($r['minutes']), 'billable' => DbBool::of($r['billable']), 'note' => (string) $r['note'],
        ], \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $this->db->all(
            'SELECT e.work_date, e.profile_id, p.display_name AS person, c.name AS code_name, ct.name AS customer, e.minutes, e.billable, e.note
               FROM time_entries e
               JOIN time_codes c ON c.tenant_id = e.tenant_id AND c.id = e.time_code_id
               LEFT JOIN contacts ct ON ct.tenant_id = c.tenant_id AND ct.id = c.contact_id
               LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND e.work_date >= :from AND e.work_date <= :to AND e.running_since IS NULL AND (:everyone = 1 OR e.profile_id = :me)
              ORDER BY e.work_date DESC, e.id DESC LIMIT :limit',
            $this->scope($tenantId, $callerId, $hasPermission) + [':limit' => $limit]
        ), $tenantId, ['person' => 'profile_id']));
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        return (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM time_entries e
              WHERE e.tenant_id = :tenant_id AND e.work_date >= :from AND e.work_date <= :to AND e.running_since IS NULL AND (:everyone = 1 OR e.profile_id = :me)',
            $this->scope($tenantId, $callerId, $hasPermission)
        )['n'] ?? 0);
    }

    public function requiredPermission(): string
    {
        return CorePermissions::TIME_LOG;
    }

    /**
     * @param callable(string, int|null=): bool $hasPermission
     * @return array<string, int|string>
     */
    private function scope(int $tenantId, int $callerId, callable $hasPermission): array
    {
        return [':tenant_id' => $tenantId, ':from' => $this->from, ':to' => $this->to, ':everyone' => $hasPermission(CorePermissions::TIME_READ_ALL) ? 1 : 0, ':me' => $callerId];
    }
}
