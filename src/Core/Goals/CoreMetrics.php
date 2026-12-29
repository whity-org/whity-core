<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use PDO;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Calendar\AttendanceReport;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Crm\PipelineReports;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;

/**
 * The first things Whity counts for KPIs (WHIT-1511, design section 48 §4.1,
 * register GK.8): invoiced, money received, overdue from customers, the value
 * of open deals, the win rate, new customers, bookings kept, the no-show rate
 * and overdue tasks.
 *
 * Each is asked of the service behind its own report where there is one
 * (Who owes you, Sales › Reports, the appointments report), and otherwise
 * reads the same rows with the same conditions as the list it sums up, so a
 * KPI never disagrees with what its screen shows.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class CoreMetrics
{
    /** Pages of 200 open tasks asked of Taskaat; past them the count would be a guess, so there is none. */
    private const TASK_PAGES = 10;

    /**
     * @param \Closure(int): array<string, string> $effective a workspace's settings
     * @param (\Closure(): TaskaatClient)|null $taskaat built when first asked
     * @param (\Closure(): \DateTimeImmutable)|null $clock UTC now
     * @return list<Metric>
     */
    public static function all(PDO $pdo, \Closure $effective, ?\Closure $taskaat = null, ?\Closure $clock = null): array
    {
        $db = new InventoryDb($pdo);
        $now = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return [
            new CoreMetric(
                'invoiced',
                ['en' => 'Invoiced', 'ar' => 'قيمة الفواتير'],
                ['en' => 'The total of the invoices dated in the period, tax included, less credit notes.', 'ar' => 'مجموع الفواتير المؤرخة في الفترة، شاملًا الضريبة، بعد طرح الإشعارات الدائنة.'],
                MetricValue::MONEY,
                Metric::UP,
                CorePermissions::INVOICES_READ,
                static fn (MetricRequest $r): MetricValue => self::invoiced($db, $r),
                byBranch: true,
                byOu: true,
            ),
            new CoreMetric(
                'money_received',
                ['en' => 'Money received', 'ar' => 'المبالغ المستلمة'],
                ['en' => 'Payments from customers dated in the period. Bounced cheques are left out.', 'ar' => 'دفعات العملاء المؤرخة في الفترة، من دون الشيكات المرتجعة.'],
                MetricValue::MONEY,
                Metric::UP,
                CorePermissions::PAYMENTS_READ,
                static fn (MetricRequest $r): MetricValue => self::received($db, $r),
            ),
            new CoreMetric(
                'overdue_receivables',
                ['en' => 'Overdue from customers', 'ar' => 'المتأخر على العملاء'],
                ['en' => 'What customers owe past its due date, on the last day of the period. The same as the late columns of Who owes you.', 'ar' => 'ما على العملاء بعد تاريخ استحقاقه في آخر يوم من الفترة، كما في أعمدة المتأخرات في تقرير من عليه لك.'],
                MetricValue::MONEY,
                Metric::DOWN,
                CorePermissions::INVOICES_READ,
                static function (MetricRequest $r) use ($pdo, $effective): MetricValue {
                    $books = new AccountingDb($pdo);
                    $aged = (new Receivables($books, new AccountingWorkspace(
                        $books,
                        static fn (int $tenantId): string => $effective($tenantId)[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? 'USD'
                    )))->aged($r->workspaceId, $r->asOf, BranchScope::whole());
                    $totals = $aged['totals'];

                    return self::onlyCurrency(
                        [$aged['currency'] => (int) $totals['days_1_30'] + (int) $totals['days_31_60'] + (int) $totals['days_61_90'] + (int) $totals['days_over_90']],
                        $r->currency
                    );
                },
            ),
            new CoreMetric(
                'open_deals_value',
                ['en' => 'Value of open deals', 'ar' => 'قيمة الصفقات المفتوحة'],
                ['en' => 'The value of every deal still open, in all pipelines. It is known only as it is now, so past periods can\'t be counted.', 'ar' => 'قيمة كل الصفقات المفتوحة في جميع المسارات. تُعرف قيمتها الحالية فقط، لذلك لا يمكن حساب الفترات الماضية.'],
                MetricValue::MONEY,
                Metric::UP,
                CorePermissions::DEALS_REPORTS,
                static function (MetricRequest $r) use ($db, $effective, $now): MetricValue {
                    $amounts = [];
                    foreach (self::pipelines($db, $effective, $now)->card($r->workspaceId, null)['open'] as $line) {
                        $amounts[(string) $line['currency']] = (int) $line['value_minor'];
                    }

                    return self::onlyCurrency($amounts, $r->currency);
                },
                countsPast: false,
            ),
            new CoreMetric(
                'win_rate',
                ['en' => 'Win rate', 'ar' => 'نسبة الفوز بالصفقات'],
                ['en' => 'Deals won, of all the deals won or lost in the period.', 'ar' => 'الصفقات التي كُسبت من بين كل ما كُسب أو خُسر في الفترة.'],
                MetricValue::PERCENT,
                Metric::UP,
                CorePermissions::DEALS_REPORTS,
                static function (MetricRequest $r) use ($db, $effective, $now): ?MetricValue {
                    $report = self::pipelines($db, $effective, $now)->build($r->workspaceId, 'win_rate', $r->fromAt, $r->untilAt, $r->fromAt);

                    return self::rate($report['totals']['rate'] ?? null);
                },
            ),
            new CoreMetric(
                'new_customers',
                ['en' => 'New customers', 'ar' => 'العملاء الجدد'],
                ['en' => 'Customers added to Contacts in the period.', 'ar' => 'العملاء الذين أُضيفوا إلى جهات الاتصال في الفترة.'],
                MetricValue::NUMBER,
                Metric::UP,
                CorePermissions::CONTACTS_READ,
                static fn (MetricRequest $r): MetricValue => MetricValue::count((int) ($db->one(
                    'SELECT COUNT(*) AS n FROM contacts
                      WHERE tenant_id = :tenant_id AND is_customer = TRUE AND archived_at IS NULL AND created_at >= :from AND created_at < :until',
                    [':tenant_id' => $r->workspaceId, ':from' => $r->fromAt->format('Y-m-d H:i:s'), ':until' => $r->untilAt->format('Y-m-d H:i:s')]
                )['n'] ?? 0)),
            ),
            new CoreMetric(
                'bookings_kept',
                ['en' => 'Bookings kept', 'ar' => 'الحجوزات التي حضر أصحابها'],
                ['en' => 'Bookings in the period whose customer came, as in the appointments report.', 'ar' => 'حجوزات الفترة التي حضر أصحابها، كما في تقرير المواعيد.'],
                MetricValue::NUMBER,
                Metric::UP,
                CorePermissions::CALENDAR_REPORTS,
                static fn (MetricRequest $r): MetricValue => MetricValue::count((int) self::attendance($pdo, $effective, $now, $r)['came']),
            ),
            new CoreMetric(
                'no_show_rate',
                ['en' => 'No-show rate', 'ar' => 'نسبة عدم الحضور'],
                ['en' => 'Bookings whose customer didn\'t come, of all the bookings that were due in the period.', 'ar' => 'الحجوزات التي لم يحضر أصحابها من بين كل الحجوزات المستحقة في الفترة.'],
                MetricValue::PERCENT,
                Metric::DOWN,
                CorePermissions::CALENDAR_REPORTS,
                static fn (MetricRequest $r): ?MetricValue => self::rate(self::attendance($pdo, $effective, $now, $r)['no_show_rate'] ?? null),
            ),
            new CoreMetric(
                'overdue_tasks',
                ['en' => 'Overdue tasks', 'ar' => 'المهام المتأخرة'],
                ['en' => 'Open tasks in Taskaat past their due date. It is known only as it is now, so past periods can\'t be counted.', 'ar' => 'المهام المفتوحة في Taskaat التي مضى موعدها. يُعرف عددها الحالي فقط، لذلك لا يمكن حساب الفترات الماضية.'],
                MetricValue::NUMBER,
                Metric::DOWN,
                CorePermissions::TASKS_READ,
                static fn (MetricRequest $r): MetricValue => self::overdueTasks($taskaat, $r),
                countsPast: false,
            ),
        ];
    }

    /** Invoices are always in the books' currency. A branch's share is its own lines; a unit's, the lines of it and the units beneath it. */
    private static function invoiced(InventoryDb $db, MetricRequest $r): MetricValue
    {
        $params = [':tenant_id' => $r->workspaceId, ':from' => $r->from, ':to' => $r->to];
        $where = "i.kind IN ('sale', 'sale_credit') AND i.issued_at IS NOT NULL AND i.status <> 'cancelled'
                  AND i.issue_date >= :from AND i.issue_date <= :to";
        if ($r->ouIds !== []) {
            $rows = $db->all(
                "SELECT i.currency, SUM(CASE WHEN i.kind = 'sale' THEN l.total_minor ELSE -l.total_minor END) AS amount
                   FROM acc_invoices i JOIN acc_invoice_lines l ON l.tenant_id = i.tenant_id AND l.invoice_id = i.id
                  WHERE i.tenant_id = :tenant_id AND {$where} AND l.ou_id IN (" . implode(', ', array_map('intval', $r->ouIds)) . ') GROUP BY i.currency',
                $params
            );
        } elseif ($r->branchId === null) {
            $rows = $db->all(
                "SELECT i.currency, SUM(CASE WHEN i.kind = 'sale' THEN i.total_minor ELSE -i.total_minor END) AS amount
                   FROM acc_invoices i WHERE i.tenant_id = :tenant_id AND {$where} GROUP BY i.currency",
                $params
            );
        } else {
            $rows = $db->all(
                "SELECT i.currency, SUM(CASE WHEN i.kind = 'sale' THEN l.total_minor ELSE -l.total_minor END) AS amount
                   FROM acc_invoices i JOIN acc_invoice_lines l ON l.tenant_id = i.tenant_id AND l.invoice_id = i.id
                  WHERE i.tenant_id = :tenant_id AND {$where} AND l.ou_id = :ou_id GROUP BY i.currency",
                $params + [':ou_id' => $r->branchId]
            );
        }

        return self::onlyCurrency(self::amounts($rows), $r->currency);
    }

    private static function received(InventoryDb $db, MetricRequest $r): MetricValue
    {
        return self::onlyCurrency(self::amounts($db->all(
            "SELECT p.currency, SUM(p.amount_minor) AS amount FROM acc_payments p
              WHERE p.tenant_id = :tenant_id AND p.direction = 'in' AND p.status = 'posted' AND p.paid_on >= :from AND p.paid_on <= :to
              GROUP BY p.currency",
            [':tenant_id' => $r->workspaceId, ':from' => $r->from, ':to' => $r->to]
        )), $r->currency);
    }

    /**
     * @param (\Closure(): TaskaatClient)|null $taskaat
     */
    private static function overdueTasks(?\Closure $taskaat, MetricRequest $r): MetricValue
    {
        $client = $taskaat !== null ? $taskaat() : null;
        if ($client === null || !$client->connection()->isConnected($r->workspaceId)) {
            throw new \RuntimeException('Taskaat is not connected');
        }
        $tasks = [];
        $cursor = null;
        for ($page = 0; $page < self::TASK_PAGES; $page++) {
            $result = $client->callJson($r->workspaceId, 'list_task_records', ['status' => 'open', 'limit' => 200] + ($cursor === null ? [] : ['cursor' => $cursor]));
            array_push($tasks, ...(is_array($result['tasks'] ?? null) ? array_values($result['tasks']) : []));
            $cursor = $result['next_cursor'] ?? null;
            if (!is_string($cursor) || $cursor === '') {
                $cursor = null;
                break;
            }
        }
        if ($cursor !== null) {
            throw new \RuntimeException('More open tasks in Taskaat than one count reads');
        }
        $overdue = 0;
        foreach ($tasks as $task) {
            $due = is_array($task) && is_string($task['due_date'] ?? null) ? substr($task['due_date'], 0, 10) : '';
            if (KpiPeriods::isDay($due) && $due < $r->asOf) {
                $overdue++;
            }
        }

        return MetricValue::count($overdue);
    }

    /**
     * @param \Closure(int): array<string, string> $effective
     * @param \Closure(): \DateTimeImmutable $now
     */
    private static function pipelines(InventoryDb $db, \Closure $effective, \Closure $now): PipelineReports
    {
        return new PipelineReports(
            $db,
            new Pipelines($db),
            static fn (int $tenantId): \DateTimeZone => CalendarSettings::fromSettings($effective($tenantId))->zone,
            $now,
        );
    }

    /**
     * The totals of the appointments report for the period.
     *
     * @param \Closure(int): array<string, string> $effective
     * @param \Closure(): \DateTimeImmutable $now
     * @return array<string, mixed>
     */
    private static function attendance(PDO $pdo, \Closure $effective, \Closure $now, MetricRequest $r): array
    {
        $report = (new AttendanceReport($pdo, new CalendarRepository($pdo), new ServiceRepository($pdo)))->build(
            $r->workspaceId,
            $r->fromAt,
            $r->untilAt,
            $r->fromAt,
            'source',
            [],
            CalendarSettings::fromSettings($effective($r->workspaceId)),
            $now()
        );
        if ($report['truncated']) {
            throw new \RuntimeException('More bookings in the period than the report counts');
        }

        return $report['totals'];
    }

    private static function rate(mixed $rate): ?MetricValue
    {
        return is_float($rate) || is_int($rate) ? MetricValue::percent((int) round($rate * 10000)) : null;
    }

    /**
     * @param list<array<string, mixed>> $rows `currency` and `amount`
     * @return array<string, int>
     */
    private static function amounts(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['currency']] = (int) $row['amount'];
        }

        return $out;
    }

    /**
     * The amount in the KPI's currency, naming the others: they are never added up (CU.1-CU.4).
     *
     * @param array<string, int> $amounts by currency
     */
    private static function onlyCurrency(array $amounts, ?string $currency): MetricValue
    {
        $currency ??= (string) (array_key_first($amounts) ?? 'USD');

        return MetricValue::money($amounts[$currency] ?? 0, $currency, array_map('strval', array_keys(array_filter($amounts, static fn (int $a): bool => $a !== 0))));
    }
}
