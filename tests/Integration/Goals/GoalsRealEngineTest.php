<?php

declare(strict_types=1);

namespace Tests\Integration\Goals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Goals\GoalProgress;
use Whity\Core\Goals\Goals;
use Whity\Core\Goals\GoalsDailyJob;
use Whity\Core\Goals\GoalsRejectedException;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * Goals against the real schema (WHIT-1512, design section 48 §3, §7, §10):
 * who sees a goal and who changes it, a number that stays hidden behind its
 * KPI's permission all the way up, check-ins with the counted verdict beside
 * the person's view, the history of targets and dates, closing, the daily
 * snapshot, the one quiet reminder, and that workspaces never meet.
 *
 * Example Bakery sets its goals on 1 December 2026. Amro runs the company,
 * Awss manages Downtown, Ahmad works at Downtown and Emad at Harbour.
 */
final class GoalsRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;
    private const AHMAD = 13;
    private const EMAD = 15;
    private const DOWNTOWN = 21;
    private const HARBOUR = 22;

    private PDO $pdo;
    private Goals $goals;
    private Kpis $kpis;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (15, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug) VALUES (21, 1, 'Downtown', 'downtown'), (22, 1, 'Harbour', 'harbour'), (23, 2, 'Cafe', 'cafe')");
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, ou_id) VALUES
             (11, 1, {$role}, 'active', NULL), (12, 1, {$role}, 'active', 21), (13, 1, {$role}, 'active', 21), (15, 1, {$role}, 'active', 22), (11, 2, {$role}, 'active', 23)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->now = new \DateTimeImmutable('2026-12-01 09:00:00', new \DateTimeZone('UTC'));
        $db = new InventoryDb($this->pdo);
        $settings = static fn (int $tenantId): array => [SettingsRegistry::BILLING_DEFAULT_CURRENCY => 'USD', SettingsRegistry::TIMEZONE => 'UTC'];
        $now = fn (): \DateTimeImmutable => $this->now;
        $this->goals = new Goals($db, $settings, $now, new AuditLogger($this->pdo));
        $this->kpis = new Kpis($db, new MetricRegistry([]), $settings, $now);
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAGoalTypedByHandSaysWhoTypedItAndKeepsTheCountedVerdictBesideThePersonsView(): void
    {
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'hand', 'owner_profile_id' => self::AHMAD]));
        $goal = $this->goals->get(1, $id, $this->ahmad());
        self::assertSame(GoalProgress::JUST_STARTED, $goal['verdict']);
        self::assertNull($goal['progress']);
        self::assertNull($goal['typed']);
        self::assertCount(1, $goal['snapshots'], 'snapshots begin on the day a goal is made');

        $this->refused(403, fn () => $this->goals->checkIn(1, $id, $this->emad(), ['view' => 'on_track', 'body' => 'Fine']));
        $this->now = new \DateTimeImmutable('2026-12-16 09:00:00', new \DateTimeZone('UTC'));
        $this->goals->checkIn(1, $id, $this->ahmad(), ['view' => 'on_track', 'body' => 'Four new cafes said yes.', 'progress' => '20']);

        $goal = $this->goals->get(1, $id, $this->ahmad());
        self::assertSame(2000, $goal['progress']);
        self::assertSame('Ahmad Khalil', $goal['typed']['by']['name'], 'a guess never looks like a count');
        // Half the month has gone and it is a fifth of the way: behind, whatever Ahmad thinks.
        self::assertSame(GoalProgress::BEHIND, $goal['verdict']);
        self::assertSame('on_track', $goal['updates'][0]['view']);
        self::assertSame(GoalProgress::BEHIND, $goal['updates'][0]['counted_verdict']);
        self::assertFalse($goal['can']['edit'], 'the owner checks in, a manager changes it');
        self::assertTrue($goal['can']['check_in']);

        $this->refused(422, fn () => $this->goals->checkIn(1, $id, $this->ahmad(), ['view' => 'on_track', 'body' => 'x', 'progress' => '101']));
        $this->refused(422, fn () => $this->goals->checkIn(1, $id, $this->ahmad(), ['view' => 'sure', 'body' => 'x']));
        $this->refused(422, fn () => $this->goals->checkIn(1, $id, $this->ahmad(), ['view' => 'unsure', 'body' => ' ']));
    }

    public function testAKpisHiddenNumberStaysHiddenInTheGoalAndInEveryGoalAveragedFromIt(): void
    {
        $kpi = $this->kpis->create(1, $this->amro(), ['name' => 'Cafes supplied', 'source' => 'typed', 'unit' => 'number', 'shown_to_all' => false, 'cadence' => 'month']);
        $this->kpis->enter(1, $kpi, $this->amro(), ['date' => '2026-12-01', 'value' => '2927']);

        $top = $this->goals->create(1, $this->amro(), $this->goal(['title' => 'Grow the wholesale side', 'progress_from' => 'goals']));
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'kpi', 'kpi_id' => $kpi, 'start_value' => '0', 'target_value' => '7319', 'parent_id' => $top]));

        $amro = $this->goals->get(1, $id, $this->amro());
        self::assertSame(3999, $amro['progress']);
        self::assertSame('7319', $amro['kpi']['target']);
        self::assertSame(3999, $this->goals->get(1, $top, $this->amro())['progress'], 'the average of the goals below');

        $ahmad = $this->ahmad();
        foreach ([$this->goals->get(1, $id, $ahmad), $this->goals->get(1, $top, $ahmad), $this->goals->list(1, $ahmad)] as $answer) {
            $json = (string) json_encode($answer);
            foreach (['7319', '2927', '3999'] as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
        }
        $seen = $this->goals->get(1, $id, $ahmad);
        self::assertFalse($seen['progress_visible']);
        self::assertSame(GoalProgress::JUST_STARTED, $seen['verdict'], 'the verdict is for everyone');
        self::assertFalse($this->goals->get(1, $top, $ahmad)['progress_visible']);

        // Only someone who sees the number sets a goal on it or moves its target.
        $writer = $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ, CorePermissions::GOALS_WRITE], [self::DOWNTOWN]);
        $this->refused(403, fn () => $this->goals->create(1, $writer, $this->goal(['level' => 'person', 'person_profile_id' => self::AHMAD, 'progress_from' => 'kpi', 'kpi_id' => $kpi, 'target_value' => '10'])));
        $mine = $this->goals->create(1, $this->amro(), $this->goal(['level' => 'person', 'person_profile_id' => self::AHMAD, 'progress_from' => 'kpi', 'kpi_id' => $kpi, 'target_value' => '10']));
        self::assertTrue($this->goals->get(1, $mine, $writer)['can']['edit']);
        self::assertFalse($this->goals->get(1, $mine, $writer)['can']['edit_target']);
        $this->refused(403, fn () => $this->goals->update(1, $mine, $writer, ['target_value' => '8000']));
        self::assertSame([], $this->goals->choices(1, $writer)['kpis']);
    }

    public function testABranchsGoalIsForThePeopleWhoReachItAndAManagerMakesOnlyTheirOwnBranchs(): void
    {
        $awss = $this->awss();
        $id = $this->goals->create(1, $awss, $this->goal(['level' => 'branch', 'branch_id' => self::DOWNTOWN, 'progress_from' => 'hand']));
        $this->refused(403, fn () => $this->goals->create(1, $awss, $this->goal(['level' => 'branch', 'branch_id' => self::HARBOUR, 'progress_from' => 'hand'])));
        $this->refused(403, fn () => $this->goals->create(1, $awss, $this->goal(['progress_from' => 'hand'])));
        $this->refused(403, fn () => $this->goals->create(1, $this->ahmad(), $this->goal(['level' => 'branch', 'branch_id' => self::DOWNTOWN, 'progress_from' => 'hand'])));

        self::assertSame('Downtown', $this->goals->get(1, $id, $this->ahmad())['branch']['name']);
        $this->refused(404, fn () => $this->goals->get(1, $id, $this->emad()));
        self::assertSame([], $this->goals->list(1, $this->emad()));
        self::assertSame([$id], array_column($this->goals->list(1, $this->amro(), ['branch_id' => self::DOWNTOWN]), 'id'));

        $choices = $this->goals->choices(1, $awss);
        self::assertSame(['branch', 'person'], $choices['levels']);
        self::assertSame([self::DOWNTOWN], array_column($choices['branches'], 'id'));
        self::assertSame(['Ahmad Khalil', 'Awss Haddad'], array_column($choices['people'], 'name'));
    }

    public function testAPersonalGoalIsForThePersonAndTheirManagerOnly(): void
    {
        $awss = $this->awss();
        $id = $this->goals->create(1, $awss, $this->goal(['level' => 'person', 'person_profile_id' => self::AHMAD, 'progress_from' => 'hand']));
        $this->refused(403, fn () => $this->goals->create(1, $awss, $this->goal(['level' => 'person', 'person_profile_id' => self::EMAD, 'progress_from' => 'hand'])));

        $mine = $this->goals->get(1, $id, $this->ahmad());
        self::assertSame('Ahmad Khalil', $mine['owner']['name'], 'the person owns it unless told otherwise');
        self::assertTrue($mine['can']['check_in']);
        self::assertFalse($mine['can']['close']);
        self::assertSame([$id], array_column($this->goals->list(1, $this->ahmad(), ['mine' => true]), 'id'));
        self::assertTrue($this->goals->get(1, $id, $awss)['can']['close']);
        self::assertTrue($this->goals->get(1, $id, $this->amro())['can']['close']);
        $this->refused(404, fn () => $this->goals->get(1, $id, $this->emad()));
        $this->refused(404, fn () => $this->goals->get(1, $id, $this->viewer(self::EMAD, [CorePermissions::GOALS_READ, CorePermissions::GOALS_WRITE], [self::HARBOUR])));
    }

    public function testChangingATargetOrADateIsKeptAndATargetsAmountsOnlyForThoseWhoSeeTheNumber(): void
    {
        $kpi = $this->kpis->create(1, $this->amro(), ['name' => 'Cafes supplied', 'source' => 'typed', 'unit' => 'number', 'shown_to_all' => false]);
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'kpi', 'kpi_id' => $kpi, 'target_value' => '40']));
        $this->goals->update(1, $id, $this->amro(), ['target_value' => '50', 'period_to' => '2027-01-31', 'title' => 'Fifty cafes by the end of January']);

        $changes = array_values(array_filter($this->goals->get(1, $id, $this->amro())['updates'], static fn (array $u): bool => $u['kind'] === 'change'));
        self::assertEqualsCanonicalizing([['period_to', '2026-12-31', '2027-01-31'], ['target_value', '40', '50']], array_map(static fn (array $u): array => [$u['field'], $u['old_value'], $u['new_value']], $changes));
        self::assertSame('Amro Saleh', $changes[0]['by']['name']);

        $theirs = array_values(array_filter($this->goals->get(1, $id, $this->ahmad())['updates'], static fn (array $u): bool => $u['field'] === 'target_value'));
        self::assertNull($theirs[0]['old_value']);
        self::assertNull($theirs[0]['new_value']);

        $logged = $this->rows("SELECT metadata FROM audit_log WHERE action = 'goal.updated'");
        self::assertCount(1, $logged);
        self::assertStringNotContainsString('50', (string) $logged[0]['metadata'], 'the audit log never holds an amount');
        $this->refused(422, fn () => $this->goals->update(1, $id, $this->amro(), ['kpi_id' => $kpi]));
        $this->refused(422, fn () => $this->goals->update(1, $id, $this->amro(), ['period_to' => '2026-11-30']));
    }

    public function testAClosedGoalKeepsItsNumbersAndTakesNoMoreCheckIns(): void
    {
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'hand']));
        $this->goals->checkIn(1, $id, $this->amro(), ['view' => 'on_track', 'body' => 'Done early.', 'progress' => '100']);
        self::assertSame(GoalProgress::REACHED, $this->goals->get(1, $id, $this->amro())['verdict']);

        $this->refused(403, fn () => $this->goals->close(1, $id, $this->ahmad(), ['result' => 'reached']));
        $this->goals->close(1, $id, $this->amro(), ['result' => 'reached', 'lesson' => 'Visiting in person worked better than calling.']);
        $this->pdo->exec('UPDATE goals SET hand_progress = 10 WHERE id = ' . $id);

        $goal = $this->goals->get(1, $id, $this->ahmad());
        self::assertSame('closed', $goal['state']);
        self::assertSame(10000, $goal['progress'], 'its numbers stop changing');
        self::assertSame('reached', $goal['verdict']);
        self::assertSame('Amro Saleh', $goal['closed']['by']['name']);
        self::assertSame([], $this->goals->list(1, $this->ahmad()));
        self::assertSame([$id], array_column($this->goals->list(1, $this->ahmad(), ['state' => 'closed']), 'id'));
        $this->refused(409, fn () => $this->goals->checkIn(1, $id, $this->amro(), ['view' => 'on_track', 'body' => 'More']));
        $this->refused(409, fn () => $this->goals->update(1, $id, $this->amro(), ['title' => 'x']));
    }

    public function testAGoalCannotSupportItselfOrAGoalBelowIt(): void
    {
        $top = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'goals']));
        $middle = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'goals', 'parent_id' => $top]));
        $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'hand', 'parent_id' => $middle]));
        $this->refused(422, fn () => $this->goals->update(1, $top, $this->amro(), ['parent_id' => $top]));
        $this->refused(422, fn () => $this->goals->update(1, $top, $this->amro(), ['parent_id' => $middle]));
        self::assertSame(1, $this->goals->get(1, $top, $this->amro())['goals_below']);
        self::assertSame(GoalProgress::JUST_STARTED, $this->goals->get(1, $top, $this->amro())['verdict']);
    }

    public function testTheDailyJobTakesOneSnapshotADayAndRemindsOnceUntilTheOwnerChecksIn(): void
    {
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'hand', 'owner_profile_id' => self::AHMAD]));
        $told = [];
        $job = new GoalsDailyJob(fn (): Goals => $this->goals, static function (int $tenantId, int $profileId, string $type, array $message) use (&$told): void {
            $told[] = [$tenantId, $profileId, $type, $message['url']];
        });

        self::assertSame(['snapshots' => 0, 'reminders' => 0], $job->handle([]), 'today\'s snapshot was taken when it was made');
        $this->now = new \DateTimeImmutable('2026-12-09 09:00:00', new \DateTimeZone('UTC'));
        self::assertSame(['snapshots' => 1, 'reminders' => 1], $job->handle([]));
        self::assertSame([[1, self::AHMAD, 'goals.check_in_due', '/goals/' . $id]], $told);
        self::assertSame(['snapshots' => 0, 'reminders' => 0], $job->handle([]), 'once a day');
        $this->now = new \DateTimeImmutable('2026-12-12 09:00:00', new \DateTimeZone('UTC'));
        self::assertSame(1, $job->handle([])['snapshots']);
        self::assertCount(1, $told, 'one quiet reminder');

        $this->goals->checkIn(1, $id, $this->ahmad(), ['view' => 'unsure', 'body' => 'Two cafes are thinking about it.', 'progress' => '10']);
        $this->now = new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC'));
        $job->handle([]);
        self::assertCount(2, $told);
        self::assertSame(['2026-12-01', '2026-12-09', '2026-12-12', '2026-12-20'], array_column($this->goals->get(1, $id, $this->amro())['snapshots'], 'on_date'));
    }

    public function testWorkspacesNeverMeetAndProgressFromTasksWaitsForTaskaat(): void
    {
        $id = $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'hand']));
        $this->refused(404, fn () => $this->goals->get(2, $id, $this->amro()));
        self::assertSame([], $this->goals->list(2, $this->amro()));
        $this->refused(404, fn () => $this->goals->checkIn(2, $id, $this->amro(), ['view' => 'on_track', 'body' => 'x']));

        $this->refused(422, fn () => $this->goals->create(1, $this->amro(), $this->goal(['progress_from' => 'tasks'])));
        $this->refused(422, fn () => $this->goals->create(1, $this->amro(), $this->goal(['title' => '  '])));
        $this->refused(422, fn () => $this->goals->create(1, $this->amro(), $this->goal(['period_to' => '2026-11-01'])));
    }

    /**
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function goal(array $more = []): array
    {
        return $more + ['title' => 'Supply ten new cafes by the end of December', 'level' => 'workspace', 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'progress_from' => 'hand'];
    }

    private function amro(): KpiViewer
    {
        return $this->viewer(self::AMRO, [CorePermissions::GOALS_READ, CorePermissions::GOALS_WRITE, CorePermissions::GOALS_MANAGE, CorePermissions::KPIS_ENTER]);
    }

    private function awss(): KpiViewer
    {
        return $this->viewer(self::AWSS, [CorePermissions::GOALS_READ, CorePermissions::GOALS_WRITE], [self::DOWNTOWN]);
    }

    private function ahmad(): KpiViewer
    {
        return $this->viewer(self::AHMAD, [CorePermissions::GOALS_READ], [self::DOWNTOWN]);
    }

    private function emad(): KpiViewer
    {
        return $this->viewer(self::EMAD, [CorePermissions::GOALS_READ], [self::HARBOUR]);
    }

    /**
     * @param list<string> $permissions
     * @param list<int> $branches
     */
    private function viewer(int $profile, array $permissions, array $branches = []): KpiViewer
    {
        return new KpiViewer(
            $profile,
            static fn (string $p): bool => in_array($p, $permissions, true),
            static fn (int $ou): bool => in_array($ou, $branches, true),
        );
    }

    public function testAGoalWithoutWordsOrWithTooManySaysWhich(): void
    {
        foreach ([' ' => ['field' => 'title', 'code' => 'text_empty'], str_repeat('a', 301) => ['field' => 'title', 'code' => 'text_long', 'max' => 300]] as $title => $why) {
            try {
                $this->goals->create(1, $this->amro(), $this->goal(['title' => $title, 'progress_from' => 'hand']));
                self::fail('The title was accepted.');
            } catch (GoalsRejectedException $e) {
                self::assertSame($why, $e->extra);
            }
        }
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
