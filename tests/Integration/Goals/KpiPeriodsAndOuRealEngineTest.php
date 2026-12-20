<?php

declare(strict_types=1);

namespace Tests\Integration\Goals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMetric;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Goals\GoalsRejectedException;
use Whity\Core\Goals\HostPeriodCalendars;
use Whity\Core\Goals\KpiCounter;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Metrics\CalendarPeriod;
use Whity\Sdk\Metrics\CountsByOu;
use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;
use Whity\Sdk\Metrics\PeriodCalendarRejected;
use Whity\Sdk\PluginInterface;

/**
 * KPIs by the workspace's own periods and for a unit with the units beneath it
 * (#2863), against the real schema: calendars that never overlap, a KPI
 * counted for each term, the days between terms, a unit's tree, a plugin that
 * keeps its own calendar and no other's, and week, month, quarter and branch
 * KPIs exactly as before.
 *
 * Example Bakery runs a training school with terms, on 14 December 2026.
 */
final class KpiPeriodsAndOuRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;

    private PDO $pdo;
    private Kpis $kpis;
    private KpiCounter $counter;
    private \DateTimeImmutable $now;
    /** @var list<MetricRequest> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active'), (11, 2, {$role}, 'active')");
        // The school, with its kitchen department and the pastry class in it; and the shop beside it.
        $this->pdo->exec(
            "INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug) VALUES
             (21, 1, NULL, 'School', 'school'), (24, 1, 21, 'Kitchen', 'kitchen'), (25, 1, 24, 'Pastry class', 'pastry'),
             (22, 1, NULL, 'Shop', 'shop'), (23, 2, NULL, 'Cafe', 'cafe')"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->now = new \DateTimeImmutable('2026-12-14 09:00:00', new \DateTimeZone('UTC'));
        $count = function (MetricRequest $r): MetricValue {
            $this->asked[] = $r;

            return MetricValue::count((int) substr($r->from, 5, 2));
        };
        $registry = new MetricRegistry([
            self::scoped('pass_rate', $count, true),
            self::scoped('enrolled', $count, false),
            new FakeMetric('invoiced', CorePermissions::INVOICES_READ, $count, MetricValue::NUMBER, byBranch: true),
        ]);
        $db = new InventoryDb($this->pdo);
        $settings = static fn (int $tenantId): array => [SettingsRegistry::BILLING_DEFAULT_CURRENCY => 'USD', SettingsRegistry::TIMEZONE => 'UTC'];
        $now = fn (): \DateTimeImmutable => $this->now;
        $this->kpis = new Kpis($db, $registry, $settings, $now, new AuditLogger($this->pdo));
        $this->counter = new KpiCounter($db, $this->kpis, $registry, $now);
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAKpiByTermIsCountedForEachTermThatHasStartedAndNamesIt(): void
    {
        $calendar = $this->terms();
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Pass rate', 'source' => 'counted', 'metric' => 'pass_rate', 'cadence' => 'period', 'period_calendar_id' => $calendar]);
        self::assertTrue($this->counter->now(1, $this->row($id), self::AMRO));

        self::assertSame(
            [['2025-09-01', '2025-12-20'], ['2026-01-10', '2026-06-15'], ['2026-09-01', '2026-12-20']],
            array_map(static fn (MetricRequest $r): array => [$r->from, $r->to], $this->asked),
            'a term that has not started yet is not asked for'
        );
        self::assertNotNull($this->asked[2]->periodId);
        self::assertNull($this->asked[2]->periodKey, 'a term made in the settings has no key');
        self::assertSame('2026-12-14', $this->asked[2]->asOf);

        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertSame('period', $kpi['cadence']);
        self::assertSame('Terms', $kpi['period_calendar']['name']);
        self::assertSame(['en' => '2026/27 Term 1', 'ar' => 'الفصل الأول 2026/27'], $kpi['latest']['period_names']);
        self::assertTrue($kpi['latest']['running']);
        self::assertSame('2025/26 Term 2', $kpi['last_complete']['period_names']['en']);
        self::assertNull($kpi['branch']);
        self::assertNull($kpi['ou']);
    }

    public function testBetweenTwoTermsTheLastTwoAreCountedAndATypedNumberNeedsADayInATerm(): void
    {
        $calendar = $this->terms();
        $this->now = new \DateTimeImmutable('2026-08-01 09:00:00', new \DateTimeZone('UTC'));
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Enrolled', 'source' => 'counted', 'metric' => 'enrolled', 'cadence' => 'period', 'period_calendar_id' => $calendar]);
        $this->counter->now(1, $this->row($id), self::AMRO);
        self::assertSame(['2025-09-01', '2026-01-10'], array_map(static fn (MetricRequest $r): string => $r->from, $this->asked));
        self::assertFalse($this->kpis->get(1, $id, $this->manager())['latest']['running']);

        $typed = $this->kpis->create(1, $this->manager(), ['name' => 'Satisfaction', 'source' => 'typed', 'unit' => 'percent', 'cadence' => 'period', 'period_calendar_id' => $calendar]);
        $this->refused(422, fn () => $this->kpis->enter(1, $typed, $this->manager(), ['date' => '2026-07-01', 'value' => '80']));
        $this->kpis->enter(1, $typed, $this->manager(), ['date' => '2026-03-01', 'value' => '80']);
        $kpi = $this->kpis->get(1, $typed, $this->manager());
        self::assertSame(['2026-01-10', '2026-06-15', '80'], [$kpi['latest']['period_from'], $kpi['latest']['period_to'], $kpi['latest']['value']]);
    }

    public function testACalendarNeverOverlapsBelongsToItsWorkspaceAndStaysWhileAKpiUsesIt(): void
    {
        $this->refused(422, fn () => $this->kpis->calendars()->create(1, ['name' => 'Terms', 'periods' => [
            ['name' => 'Term 1', 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-20'],
            ['name' => 'Term 2', 'starts_on' => '2026-12-20', 'ends_on' => '2027-03-31'],
        ]]));
        $this->refused(422, fn () => $this->kpis->calendars()->create(1, ['name' => 'Terms', 'periods' => [['name' => 'Term 1', 'starts_on' => '2026-12-20', 'ends_on' => '2026-09-01']]]));

        $calendar = $this->terms();
        $this->refused(422, fn () => $this->kpis->create(2, $this->manager(), ['name' => 'Pass rate', 'source' => 'counted', 'metric' => 'pass_rate', 'cadence' => 'period', 'period_calendar_id' => $calendar]));
        self::assertSame([], $this->kpis->calendars()->list(2), 'another workspace sees none of it');

        // Moving a term keeps its id; one left out is removed.
        $terms = $this->kpis->calendars()->get(1, $calendar)['periods'];
        $this->kpis->calendars()->update(1, $calendar, ['periods' => [
            ['id' => $terms[0]['id'], 'name' => '2025/26 Term 1', 'starts_on' => '2025-09-02', 'ends_on' => '2025-12-20'],
        ]]);
        $after = $this->kpis->calendars()->get(1, $calendar)['periods'];
        self::assertSame([[$terms[0]['id'], '2025-09-02']], array_map(static fn (array $p): array => [$p['id'], $p['starts_on']], $after));

        $this->kpis->create(1, $this->manager(), ['name' => 'Pass rate', 'source' => 'counted', 'metric' => 'pass_rate', 'cadence' => 'period', 'period_calendar_id' => $calendar]);
        $this->refused(409, fn () => $this->kpis->calendars()->delete(1, $calendar));
        self::assertSame(1, $this->kpis->calendars()->get(1, $calendar)['kpi_count']);

        $spare = $this->kpis->calendars()->create(1, ['name' => 'Fiscal years', 'periods' => [['name' => 'FY 2026', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']]]);
        $this->kpis->calendars()->delete(1, $spare);
        self::assertSame(['Terms'], array_column($this->kpis->calendars()->list(1), 'name'));
        $log = array_column($this->rows("SELECT action FROM audit_log WHERE action LIKE 'kpi_calendar.%' ORDER BY id"), 'action');
        self::assertSame(['kpi_calendar.created', 'kpi_calendar.updated', 'kpi_calendar.created', 'kpi_calendar.removed'], $log);
    }

    public function testAPluginKeepsItsOwnCalendarInStepAndPeopleCannotChangeIt(): void
    {
        $plugin = self::plugin('acme-school');
        PluginIdentity::bind($plugin, 'acme-school');
        $service = new HostPeriodCalendars($this->kpis->calendars());
        $terms = $service->for($plugin);

        $terms->sync('terms', ['en' => 'Terms', 'ar' => 'الفصول'], [
            new CalendarPeriod('t1', ['en' => 'Term 1'], '2026-09-01', '2026-12-20'),
            new CalendarPeriod('t2', ['en' => 'Term 2'], '2027-01-10', '2027-06-15'),
        ]);
        $first = $terms->periods('terms');
        // Again, with Term 1 moved and Term 2 gone: Term 1 keeps its id.
        $terms->sync('terms', ['en' => 'Terms', 'ar' => 'الفصول'], [new CalendarPeriod('t1', ['en' => 'Term 1'], '2026-09-02', '2026-12-20')]);
        $second = $terms->periods('terms');
        self::assertCount(1, $second);
        self::assertSame([$first[0]->id, '2026-09-02'], [$second[0]->id, $second[0]->startsOn]);

        $calendar = $this->kpis->calendars()->list(1)[0];
        self::assertSame('acme_school', $calendar['plugin']);
        $this->refused(409, fn () => $this->kpis->calendars()->update(1, $calendar['id'], ['name' => 'Mine now']));
        $this->refused(409, fn () => $this->kpis->calendars()->delete(1, $calendar['id']));

        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Pass rate', 'source' => 'counted', 'metric' => 'pass_rate', 'cadence' => 'period', 'period_calendar_id' => $calendar['id']]);
        $this->counter->now(1, $this->row($id), self::AMRO);
        self::assertSame('t1', $this->asked[0]->periodKey, 'the metric is told the plugin\'s own key');

        try {
            $terms->sync('terms', ['en' => 'Terms'], [
                new CalendarPeriod('a', ['en' => 'A'], '2026-09-01', '2026-10-01'),
                new CalendarPeriod('b', ['en' => 'B'], '2026-10-01', '2026-11-01'),
            ]);
            self::fail('overlapping periods are refused');
        } catch (PeriodCalendarRejected $e) {
            self::assertStringContainsString('overlap', $e->getMessage());
        }
        try {
            $terms->remove('terms');
            self::fail('a calendar a KPI is counted by stays');
        } catch (PeriodCalendarRejected) {
        }

        $other = self::plugin('other-app');
        PluginIdentity::bind($other, 'other-app');
        self::assertSame([], $service->for($other)->periods('terms'), 'another plugin\'s calendar of the same key is not its own');
        self::assertFalse($service->for($other)->remove('terms'));

        TenantContext::reset();
        $this->expectException(PeriodCalendarRejected::class);
        $terms->periods('terms');
    }

    public function testAUnitsKpiIsCountedForTheUnitAndEveryUnitBeneathIt(): void
    {
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Pass rate', 'source' => 'counted', 'metric' => 'pass_rate', 'ou_id' => 21]);
        self::assertTrue($this->counter->now(1, $this->row($id), self::AMRO));
        $asked = $this->asked[0];
        self::assertSame([21, [21, 24, 25], null], [$asked->ouId, $asked->ouIds, $asked->branchId]);

        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertSame(['id' => 21, 'name' => 'School'], $kpi['ou']);
        self::assertNull($kpi['branch']);

        $shop = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ], [22]);
        self::assertSame([], array_column($this->kpis->list(1, $shop), 'id'), 'only people who reach the unit see it');
        $school = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ], [21, 24, 25]);
        self::assertSame([$id], array_column($this->kpis->list(1, $school), 'id'));

        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Enrolled', 'source' => 'counted', 'metric' => 'enrolled', 'ou_id' => 21]));
        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced', 'ou_id' => 21]));
        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Typed', 'source' => 'typed', 'unit' => 'number', 'ou_id' => 21, 'branch_id' => 22]));
        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Cafe', 'source' => 'typed', 'unit' => 'number', 'ou_id' => 23]));
        $this->refused(422, fn () => $this->kpis->update(1, $id, $this->manager(), ['ou_id' => 22]));

        $choices = $this->kpis->choices(1, $this->manager());
        self::assertSame(['pass_rate' => true, 'enrolled' => false, 'invoiced' => false], array_column($choices['metrics'], 'by_ou', 'key'));

        // The unit goes: the KPI stays the unit's, and is no longer counted.
        $this->pdo->exec('DELETE FROM organizational_units WHERE id IN (25, 24, 21)');
        $this->pdo->exec('UPDATE kpis SET ou_id = NULL WHERE id = ' . $id);
        self::assertFalse($this->counter->now(1, $this->row($id), self::AMRO));
        self::assertSame([], array_column($this->kpis->list(1, $school), 'id'));
    }

    public function testMonthAndBranchKpisAreAskedExactlyAsBefore(): void
    {
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced', 'branch_id' => 22]);
        $this->counter->now(1, $this->row($id), self::AMRO);
        self::assertCount(6, $this->asked);
        $asked = $this->asked[5];
        self::assertSame(['2026-12-01', '2026-12-31', 22, null, [], null, null], [$asked->from, $asked->to, $asked->branchId, $asked->ouId, $asked->ouIds, $asked->periodId, $asked->periodKey]);
        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertSame(['month', ['id' => 22, 'name' => 'Shop'], null, null, null], [$kpi['cadence'], $kpi['branch'], $kpi['ou'], $kpi['period_calendar'], $kpi['latest']['period_names']]);

        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Typed', 'source' => 'typed', 'unit' => 'number', 'cadence' => 'period']));
        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Typed', 'source' => 'typed', 'unit' => 'number', 'cadence' => 'month', 'period_calendar_id' => $this->terms()]));
        $this->refused(422, fn () => $this->kpis->create(1, $this->manager(), ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced', 'cadence' => 'period', 'period_calendar_id' => $this->terms()]));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Three terms: two over, one running on 14 December 2026, one not started. */
    private function terms(): int
    {
        return $this->kpis->calendars()->create(1, ['name' => ['en' => 'Terms', 'ar' => 'الفصول'], 'periods' => [
            ['name' => ['en' => '2026/27 Term 1', 'ar' => 'الفصل الأول 2026/27'], 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-20'],
            ['name' => '2025/26 Term 1', 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-20'],
            ['name' => '2025/26 Term 2', 'starts_on' => '2026-01-10', 'ends_on' => '2026-06-15'],
            ['name' => '2026/27 Term 2', 'starts_on' => '2027-01-10', 'ends_on' => '2027-06-15'],
        ]]);
    }

    /** @param \Closure(MetricRequest): ?MetricValue $count */
    private static function scoped(string $key, \Closure $count, bool $byOu): CountsByOu
    {
        return new class ($key, $count, $byOu) implements CountsByOu {
            /** @param \Closure(MetricRequest): ?MetricValue $count */
            public function __construct(private readonly string $key, private readonly \Closure $count, private readonly bool $byOu)
            {
            }

            public function key(): string
            {
                return $this->key;
            }

            public function label(): array
            {
                return ['en' => 'Pass rate', 'ar' => 'نسبة النجاح'];
            }

            public function description(): array
            {
                return ['en' => 'Learners who passed.', 'ar' => 'المتدربون الناجحون.'];
            }

            public function unit(): string
            {
                return MetricValue::NUMBER;
            }

            public function direction(): string
            {
                return Metric::UP;
            }

            public function permission(): string
            {
                return CorePermissions::GOALS_READ;
            }

            public function cadences(): array
            {
                return [Metric::MONTH, Metric::PERIOD];
            }

            public function byBranch(): bool
            {
                return false;
            }

            public function byOu(): bool
            {
                return $this->byOu;
            }

            public function countsPast(): bool
            {
                return true;
            }

            public function value(MetricRequest $request): ?MetricValue
            {
                return ($this->count)($request);
            }
        };
    }

    private static function plugin(string $name): PluginInterface
    {
        return new class ($name) extends \Tests\Unit\Core\Mail\BillingStubPlugin {
        };
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return $this->rows('SELECT * FROM kpis WHERE id = ' . $id)[0];
    }

    private function manager(): KpiViewer
    {
        return $this->viewer(self::AMRO, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE, CorePermissions::KPIS_ENTER, CorePermissions::INVOICES_READ]);
    }

    /**
     * @param list<string> $permissions
     * @param list<int> $units
     */
    private function viewer(int $profile, array $permissions, array $units = []): KpiViewer
    {
        return new KpiViewer(
            $profile,
            static fn (string $p): bool => in_array($p, $permissions, true),
            static fn (int $ou): bool => in_array($ou, $units, true),
        );
    }

    private function refused(int $status, callable $do): void
    {
        try {
            $do();
        } catch (GoalsRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);

            return;
        }
        self::fail('It should have been refused with ' . $status);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }
}
