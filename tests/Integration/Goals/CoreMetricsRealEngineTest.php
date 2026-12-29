<?php

declare(strict_types=1);

namespace Tests\Integration\Goals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Goals\CoreMetrics;
use Whity\Core\Goals\KpiPeriods;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;

/**
 * What Whity counts for KPIs, against the real schema (WHIT-1511, design
 * section 48 §4.1): each agrees with its own report, keeps to its workspace
 * and its period, never adds currencies, and counts nothing as nothing.
 */
final class CoreMetricsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private MetricRegistry $metrics;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug) VALUES (21, 1, 'Downtown', 'downtown')");
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, kind, name, is_customer, created_at) VALUES
             (41, 1, 'company', 'Example Hotel', TRUE, '2026-11-30 22:30:00'), (42, 1, 'company', 'Example School', TRUE, '2026-12-31 20:59:59'),
             (43, 1, 'company', 'Example Mill', FALSE, '2026-12-05 09:00:00'), (44, 1, 'company', 'Example Gym', TRUE, '2026-12-31 21:00:00'),
             (45, 2, 'company', 'Example Florist', TRUE, '2026-12-05 09:00:00')"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $settings = static fn (int $tenantId): array => [SettingsRegistry::BILLING_DEFAULT_CURRENCY => 'USD', SettingsRegistry::TIMEZONE => 'Asia/Amman'];
        $this->metrics = new MetricRegistry(CoreMetrics::all($this->pdo, $settings, null, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-31 12:00:00', new \DateTimeZone('UTC'))));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEveryMetricIsWellMadeAndNeedsTheDatasOwnPermission(): void
    {
        $core = array_flip(CorePermissions::all());
        $needs = [];
        foreach ($this->metrics->availableIn(1) as $key => $metric) {
            self::assertNull(MetricRegistry::problem($metric, [], static fn (string $p): bool => isset($core[$p])), $key);
            $needs[$key] = $metric->permission();
        }
        self::assertSame([
            'invoiced' => 'invoices:read', 'money_received' => 'payments:read', 'overdue_receivables' => 'invoices:read', 'open_deals_value' => 'deals:reports', 'win_rate' => 'deals:reports',
            'new_customers' => 'contacts:read', 'bookings_kept' => 'calendar:reports', 'no_show_rate' => 'calendar:reports', 'overdue_tasks' => 'tasks:read',
        ], $needs);
    }

    public function testInvoicedIsTheMonthsInvoicesLessCreditNotes(): void
    {
        $this->invoice(1, 'sale', '2026-12-01', 480000);
        $this->invoice(1, 'sale', '2026-12-31', 20000);
        $this->invoice(1, 'sale_credit', '2026-12-20', 5000);
        $this->invoice(1, 'sale', '2026-12-10', 900, status: 'cancelled');
        $this->invoice(1, 'sale', '2026-12-10', 800, issued: false);
        $this->invoice(1, 'purchase', '2026-12-10', 700);
        $this->invoice(1, 'sale', '2027-01-01', 600);
        $this->invoice(2, 'sale', '2026-12-10', 500);

        $value = $this->value('invoiced');
        self::assertSame([MetricValue::MONEY, 495000, 'USD', []], [$value?->unit, $value?->amount, $value?->currency, $value?->otherCurrencies]);

        $dinars = $this->value('invoiced', currency: 'JOD');
        self::assertSame([0, 'JOD', ['USD']], [$dinars?->amount, $dinars?->currency, $dinars?->otherCurrencies], 'another currency is named, never added');
        self::assertSame(0, $this->value('invoiced', branch: 21)?->amount, 'a branch has only its own lines');
    }

    public function testOverdueAgreesWithWhoOwesYou(): void
    {
        $this->invoice(1, 'sale', '2026-10-01', 100000, due: '2026-10-15');
        $this->invoice(1, 'sale', '2026-12-01', 30000, due: '2026-12-30');
        $this->invoice(1, 'sale', '2026-12-01', 7000, due: '2027-01-15');
        $books = new AccountingDb($this->pdo);
        $totals = (new Receivables($books, new AccountingWorkspace($books, static fn (int $t): string => 'USD')))->aged(1, '2026-12-31', BranchScope::whole())['totals'];

        self::assertSame(130000, $this->value('overdue_receivables')?->amount);
        self::assertSame($totals['days_1_30'] + $totals['days_31_60'] + $totals['days_61_90'] + $totals['days_over_90'], $this->value('overdue_receivables')->amount);
        self::assertSame(100000, $this->value('overdue_receivables', month: '2026-11')?->amount, 'as it was on the last day of November');
    }

    public function testNewCustomersAreCountedInTheWorkspacesOwnMonth(): void
    {
        // 22:30 on 30 November in UTC is already December in Amman, and 21:00 on the 31st is January.
        self::assertSame(2000, $this->value('new_customers')?->amount);
    }

    public function testTheOthersAnswerOnAnEmptyWorkspace(): void
    {
        self::assertSame(0, $this->value('money_received')?->amount);
        self::assertSame(0, $this->value('open_deals_value')?->amount);
        self::assertSame(0, $this->value('bookings_kept')?->amount);
        self::assertNull($this->value('win_rate'), 'no deal closed is no rate, not 0%');
        self::assertNull($this->value('no_show_rate'));
    }

    public function testOverdueTasksCannotBeCountedWithoutTaskaat(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->value('overdue_tasks');
    }

    private function value(string $key, string $month = '2026-12', ?string $currency = 'USD', ?int $branch = null): ?MetricValue
    {
        [$from, $to] = KpiPeriods::containing('month', $month . '-10', 1);
        [$fromAt, $untilAt] = KpiPeriods::moments($from, $to, new \DateTimeZone('Asia/Amman'));
        $metric = $this->metrics->get($key, 1);
        self::assertNotNull($metric);

        return $metric->value(new MetricRequest(1, $from, $to, $fromAt, $untilAt, $to, $branch, $metric->unit() === MetricValue::MONEY ? $currency : null));
    }

    private function invoice(int $tenant, string $kind, string $date, int $total, string $status = 'issued', bool $issued = true, ?string $due = null): void
    {
        $this->pdo->prepare(
            "INSERT INTO acc_invoices (tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor, issued_at)
             VALUES (:tenant, :kind, :number, :contact, :date, :due, :status, 'USD', :total, :issued)"
        )->execute([
            ':tenant' => $tenant, ':kind' => $kind, ':number' => uniqid('INV-'), ':contact' => $tenant === 1 ? 41 : 45, ':date' => $date, ':due' => $due,
            ':status' => $status, ':total' => $total, ':issued' => $issued ? $date . ' 09:00:00' : null,
        ]);
    }
}
