<?php

declare(strict_types=1);

namespace Tests\Integration\Goals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMetric;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Goals\GoalsRejectedException;
use Whity\Core\Goals\KpiCounter;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\KpiView;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;

/**
 * KPIs against the real schema (WHIT-1511, design section 48 §4, §10): who
 * sees a number, the verdict on the last complete period, corrections that
 * keep what they replace, the nightly count in each workspace's own day, a
 * branch's KPI, and that workspaces never meet.
 *
 * Example Bakery watches its numbers on 14 December 2026.
 */
final class KpisRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;
    /** Distinct enough to look for anywhere in an answer. */
    private const SECRET_MINOR = 7319425;

    private PDO $pdo;
    private Kpis $kpis;
    private KpiCounter $counter;
    private \DateTimeImmutable $now;
    /** @var \Closure(MetricRequest): ?MetricValue */
    private \Closure $count;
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
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug) VALUES (21, 1, 'Downtown', 'downtown'), (22, 1, 'Harbour', 'harbour'), (23, 2, 'Cafe', 'cafe')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->now = new \DateTimeImmutable('2026-12-14 09:00:00', new \DateTimeZone('UTC'));
        $this->count = static fn (): MetricValue => MetricValue::money(self::SECRET_MINOR, 'USD');
        $count = function (MetricRequest $r): ?MetricValue {
            $this->asked[] = $r;

            return ($this->count)($r);
        };
        $registry = new MetricRegistry([
            new FakeMetric('invoiced', CorePermissions::INVOICES_READ, $count, MetricValue::MONEY, byBranch: true),
            new FakeMetric('open_deals', CorePermissions::DEALS_READ, $count, MetricValue::MONEY, countsPast: false),
        ]);
        $db = new InventoryDb($this->pdo);
        // Amman is three hours ahead of UTC.
        $settings = static fn (int $tenantId): array => [SettingsRegistry::BILLING_DEFAULT_CURRENCY => 'USD', SettingsRegistry::TIMEZONE => $tenantId === 1 ? 'Asia/Amman' : 'UTC'];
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

    public function testAPersonWithoutThePermissionOfTheDataFindsNoAmountAnywhere(): void
    {
        $owner = $this->manager();
        $id = $this->counted($owner, ['targets' => [['by_date' => '2026-12-31', 'value' => '90000.01']]]);

        $reader = $this->reader();
        $seen = $this->kpis->get(1, $id, $reader);
        self::assertFalse($seen['number_visible']);
        self::assertSame(KpiView::NOT_YET, $seen['verdict'], 'whether it reached its target is for everyone');
        self::assertNull($seen['latest']['value']);
        self::assertNull($seen['target']['value']);
        self::assertSame([], $seen['trend']);
        foreach ([$seen, $this->kpis->list(1, $reader)] as $answer) {
            $json = (string) json_encode($answer);
            self::assertStringNotContainsString('73194', $json);
            self::assertStringNotContainsString('90000', $json);
        }
        self::assertSame([], $this->kpis->forHome(1, $reader), 'and it isn\'t offered for Home');
        $this->refused(403, fn () => $this->kpis->history(1, $id, $reader));

        $holder = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::INVOICES_READ]);
        self::assertSame('73194.25', $this->kpis->get(1, $id, $holder)['latest']['value']);
        self::assertSame([$id], array_column($this->kpis->forHome(1, $holder), 'id'));
    }

    public function testOnlyAHolderShowsANumberToEveryoneAndTheAuditLogKeepsItWithoutTheAmount(): void
    {
        $id = $this->counted($this->manager(), ['targets' => [['by_date' => '2026-12-31', 'value' => '90000.01']]]);
        $blind = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE]);
        $this->refused(403, fn () => $this->kpis->update(1, $id, $blind, ['shown_to_all' => true]));
        $this->refused(403, fn () => $this->kpis->setTargets(1, $id, $blind, [['by_date' => '2026-12-31', 'value' => 1]]));
        self::assertFalse($this->kpis->get(1, $id, $blind)['can']['show_to_all']);

        $this->kpis->update(1, $id, $this->manager(), ['shown_to_all' => true]);
        self::assertSame('73194.25', $this->kpis->get(1, $id, $this->reader())['latest']['value']);
        $this->kpis->update(1, $id, $blind, ['shown_to_all' => false]);
        self::assertNull($this->kpis->get(1, $id, $this->reader())['latest']['value'], 'anyone who manages may hide it again');

        $log = $this->rows("SELECT action, metadata FROM audit_log WHERE action LIKE 'kpi.%' ORDER BY id");
        self::assertSame(['kpi.created', 'kpi.shown_to_all', 'kpi.hidden_again'], array_column($log, 'action'));
        self::assertStringNotContainsString('90000', (string) json_encode($log));
        self::assertStringNotContainsString('73194', (string) json_encode($log));
    }

    public function testAMetricThePersonMayNotSeeIsNotOffered(): void
    {
        $manager = $this->viewer(self::AMRO, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE, CorePermissions::DEALS_READ]);
        self::assertSame(['open_deals'], array_column($this->kpis->choices(1, $manager)['metrics'], 'key'));
        $this->refused(422, fn () => $this->kpis->create(1, $manager, ['name' => 'Sales', 'source' => 'counted', 'metric' => 'invoiced']));
    }

    public function testANewKpiIsCountedForTheMonthsBeforeAndTheRunningOneIsNotJudged(): void
    {
        $this->count = static fn (MetricRequest $r): MetricValue => MetricValue::money((int) substr($r->from, 5, 2) * 10000, 'USD');
        $id = $this->counted($this->manager(), ['targets' => [['by_date' => '2026-11-30', 'value' => 1000], ['by_date' => '2027-06-30', 'value' => 2000]]]);

        self::assertSame(['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01'], array_map(static fn (MetricRequest $r): string => $r->from, $this->asked));
        $running = $this->asked[5];
        self::assertSame(['2026-12-31', '2026-12-14'], [$running->to, $running->asOf]);
        self::assertSame('2026-11-30 21:00', $running->fromAt->format('Y-m-d H:i'), 'a month starts when it starts in Amman');

        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertTrue($kpi['latest']['running']);
        self::assertSame('1200.00', $kpi['latest']['value']);
        self::assertSame('1100.00', $kpi['last_complete']['value']);
        self::assertSame('2026-11-30', $kpi['target']['by_date'], 'November is judged against November\'s target');
        self::assertSame(KpiView::REACHED, $kpi['verdict']);
        self::assertCount(6, $kpi['trend']);

        $this->kpis->setTargets(1, $id, $this->manager(), [['by_date' => '2026-11-30', 'value' => 1500]]);
        self::assertSame(KpiView::MISSED, $this->kpis->get(1, $id, $this->manager())['verdict']);
        $this->kpis->setTargets(1, $id, $this->manager(), [['by_date' => '2027-03-31', 'value' => 1500]]);
        self::assertSame(KpiView::NOT_YET, $this->kpis->get(1, $id, $this->manager())['verdict']);
        $this->kpis->setTargets(1, $id, $this->manager(), []);
        self::assertSame(KpiView::NO_TARGET, $this->kpis->get(1, $id, $this->manager())['verdict']);
    }

    public function testTheNightCountsEachWorkspaceOnceAfterItsOwnDayEnds(): void
    {
        $id = $this->counted($this->manager());
        TenantContext::reset();
        $this->asked = [];

        // 20:30 in UTC is 23:30 in Amman: 13 December has ended, the 14th has not.
        $this->now = new \DateTimeImmutable('2026-12-14 20:30:00', new \DateTimeZone('UTC'));
        self::assertSame(['counted' => 1, 'failed' => 0], $this->counter->night());
        self::assertSame(['2026-11-01', '2026-12-01'], array_map(static fn (MetricRequest $r): string => $r->from, $this->asked));
        /** @var list<MetricRequest> $asked */
        $asked = $this->asked;
        self::assertSame('2026-12-13', $asked[1]->asOf);
        self::assertSame(['counted' => 0, 'failed' => 0], $this->counter->night(), 'once for each day');

        $this->now = new \DateTimeImmutable('2026-12-14 21:00:00', new \DateTimeZone('UTC'));
        self::assertSame(['counted' => 1, 'failed' => 0], $this->counter->night());

        // The first night of January closes December, and November stays as it was.
        $this->count = static fn (MetricRequest $r): MetricValue => MetricValue::money($r->from === '2026-12-01' ? 500 : 100, 'USD');
        $this->now = new \DateTimeImmutable('2026-12-31 21:00:00', new \DateTimeZone('UTC'));
        self::assertSame(1, $this->counter->night()['counted']);
        TenantContext::setTenantId(1);
        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertSame(['2026-12-01', '5.00', false], [$kpi['last_complete']['period_from'], $kpi['last_complete']['value'], $kpi['last_complete']['running']]);
    }

    public function testANumberThatCannotBeCountedKeepsTheLastOneAndStopsNoOther(): void
    {
        $id = $this->counted($this->manager());
        $this->count = static function (MetricRequest $r): MetricValue {
            throw new \RuntimeException('Not now');
        };
        self::assertFalse($this->counter->now(1, $this->kpis->countable(1, $id, $this->manager()), self::AMRO));
        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertTrue($kpi['count_failed']);
        self::assertSame('73194.25', $kpi['latest']['value'], 'never zero');

        // Nothing to count is no number, and the one it had stays in the history.
        $this->count = static fn (): ?MetricValue => null;
        self::assertTrue($this->counter->now(1, $this->kpis->countable(1, $id, $this->manager()), self::AMRO));
        $kpi = $this->kpis->get(1, $id, $this->manager());
        self::assertFalse($kpi['count_failed']);
        self::assertSame('2026-10-01', $kpi['latest']['period_from']);
        self::assertNotNull($this->kpis->history(1, $id, $this->manager())[0]['replaced_at']);
    }

    public function testAMetricKnownOnlyNowIsNeverCountedForThePast(): void
    {
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Open deals', 'source' => 'counted', 'metric' => 'open_deals']);
        $this->counter->now(1, $this->kpis->countable(1, $id, $this->manager()), self::AMRO);
        self::assertSame(['2026-12-01'], array_map(static fn (MetricRequest $r): string => $r->from, $this->asked));
    }

    public function testACorrectionKeepsWhatItReplaces(): void
    {
        $manager = $this->manager();
        $id = $this->kpis->create(1, $manager, ['name' => ['en' => 'Walk-ins', 'ar' => 'زوار المحل'], 'source' => 'typed', 'unit' => 'number', 'owner_profile_id' => self::AHMAD]);
        $ahmad = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER]);
        $this->kpis->enter(1, $id, $ahmad, ['date' => '2026-11-20', 'value' => 240]);
        $this->kpis->enter(1, $id, $ahmad, ['date' => '2026-11-02', 'value' => '251.5', 'note' => 'Counted again']);

        $history = $this->kpis->history(1, $id, $manager);
        self::assertSame(['251.5', '240'], array_column($history, 'value'));
        self::assertSame($history[1]['id'], $history[0]['replaces_id']);
        self::assertNull($history[0]['replaced_at']);
        self::assertNotNull($history[1]['replaced_at']);
        self::assertSame('Ahmad Khalil', $history[0]['by']['name']);
        self::assertSame('251.5', $this->kpis->get(1, $id, $this->viewer(99, [CorePermissions::GOALS_READ]))['latest']['value'], 'a typed number is for everyone unless it was hidden');

        $this->refused(403, fn () => $this->kpis->enter(1, $id, $this->viewer(99, [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER]), ['date' => '2026-11-20', 'value' => 1]));
        $this->refused(422, fn () => $this->kpis->enter(1, $id, $ahmad, ['date' => '2027-01-01', 'value' => 1]));
        $this->refused(422, fn () => $this->kpis->enter(1, $id, $ahmad, ['date' => '2026-11-20', 'value' => 'many']));
        $this->refused(422, fn () => $this->kpis->update(1, $id, $manager, ['unit' => 'percent']));
    }

    public function testOnlyAnotherSystemSendsASentNumber(): void
    {
        $id = $this->kpis->create(1, $this->manager(), ['name' => 'Site visits', 'source' => 'sent', 'unit' => 'number']);
        $this->refused(403, fn () => $this->kpis->enter(1, $id, $this->manager(), ['date' => '2026-12-01', 'value' => 4100]));
        $this->kpis->enter(1, $id, $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER], system: true), ['date' => '2026-12-01', 'value' => 4100]);
        self::assertSame(['4100', 'sent'], [$this->kpis->get(1, $id, $this->manager())['latest']['value'], $this->kpis->get(1, $id, $this->manager())['latest']['source']]);

        $counted = $this->counted($this->manager());
        $this->refused(409, fn () => $this->kpis->enter(1, $counted, $this->manager(), ['date' => '2026-12-01', 'value' => 1]));
    }

    public function testABranchsKpiExistsOnlyForThoseWhoReachItAndNeverBecomesTheCompanys(): void
    {
        $id = $this->counted($this->manager(), ['branch_id' => 21]);
        self::assertSame(21, $this->asked[0]->branchId);
        $this->kpis->get(1, $id, $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ], [21]));
        $elsewhere = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::INVOICES_READ], [22]);
        $this->refused(404, fn () => $this->kpis->get(1, $id, $elsewhere));
        self::assertSame([], $this->kpis->list(1, $elsewhere));
        $this->refused(422, fn () => $this->counted($this->manager(), ['branch_id' => 23]));

        $this->pdo->exec('UPDATE kpis SET ou_id = NULL WHERE id = ' . $id);
        $this->asked = [];
        self::assertFalse($this->counter->now(1, $this->kpis->countable(1, $id, $this->manager()), null), 'its branch was deleted');
        self::assertSame([], $this->asked);
    }

    public function testWorkspacesNeverMeet(): void
    {
        $id = $this->counted($this->manager());
        $other = $this->manager();
        self::assertSame([], $this->kpis->list(2, $other));
        foreach ([
            fn () => $this->kpis->get(2, $id, $other),
            fn () => $this->kpis->history(2, $id, $other),
            fn () => $this->kpis->update(2, $id, $other, ['name' => 'Taken']),
            fn () => $this->kpis->setTargets(2, $id, $other, []),
            fn () => $this->kpis->enter(2, $id, $other, ['date' => '2026-12-01', 'value' => 1]),
            fn () => $this->kpis->countable(2, $id, $other),
        ] as $try) {
            $this->refused(404, $try);
        }
        $this->refused(422, fn () => $this->kpis->create(2, $other, ['name' => 'X', 'source' => 'typed', 'unit' => 'number', 'owner_profile_id' => self::AHMAD]));
    }

    public function testAnArchivedKpiLeavesTheListAndIsNotCounted(): void
    {
        $id = $this->counted($this->manager());
        $this->kpis->update(1, $id, $this->manager(), ['archived' => true]);
        self::assertSame([], $this->kpis->list(1, $this->manager()));
        self::assertSame([$id], array_column($this->kpis->list(1, $this->manager(), true), 'id'));
        self::assertSame(['counted' => 0, 'failed' => 0], $this->counter->night());
        $this->kpis->update(1, $id, $this->manager(), ['archived' => false]);
        self::assertSame([$id], array_column($this->kpis->list(1, $this->manager()), 'id'));
    }

    public function testAPersonOfSomeBranchesSeesTheirNumbersAndNotTheWholeCompanys(): void
    {
        $whole = $this->counted($this->manager());
        $theirs = $this->counted($this->manager(), ['branch_id' => 21]);
        // Reads invoices in one branch only.
        $reader = new KpiViewer(self::AHMAD, static fn (string $p): bool => in_array($p, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE, CorePermissions::INVOICES_READ], true),
            static fn (int $ou): bool => true, reads: static fn (string $permission, ?int $ou): bool => $ou === 21);
        $sees = [];
        foreach ($this->kpis->list(1, $reader) as $kpi) {
            $sees[$kpi['id']] = $kpi['number_visible'];
        }
        self::assertSame([false, true], [$sees[$whole], $sees[$theirs]]);
        $this->expectException(GoalsRejectedException::class);
        $this->kpis->create(1, $reader, ['name' => 'All of it', 'source' => 'counted', 'metric' => 'invoiced']);
    }

    /** @param array<string, mixed> $more */
    private function counted(KpiViewer $viewer, array $more = []): int
    {
        $id = $this->kpis->create(1, $viewer, ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced'] + $more);
        self::assertTrue($this->counter->now(1, $this->kpis->countable(1, $id, $viewer), $viewer->profileId));

        return $id;
    }

    private function manager(): KpiViewer
    {
        return $this->viewer(self::AMRO, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE, CorePermissions::KPIS_ENTER, CorePermissions::INVOICES_READ, CorePermissions::DEALS_READ]);
    }

    private function reader(): KpiViewer
    {
        return $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER]);
    }

    /**
     * @param list<string> $permissions
     * @param list<int> $branches
     */
    private function viewer(int $profile, array $permissions, array $branches = [], bool $system = false): KpiViewer
    {
        return new KpiViewer(
            $profile,
            static fn (string $p): bool => in_array($p, $permissions, true),
            static fn (int $ou): bool => in_array($ou, $branches, true),
            $system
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
