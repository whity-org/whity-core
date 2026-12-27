<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use Database\Migrations\AddAnswerDaysToRouteSteps;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\AnswerTime;
use Whity\Core\Document\Routing\Jobs\LateAnswersJob;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-2133: an answer is late after the step's own working days, else the
 * workspace's, and people are told of it once.
 */
final class LateAnswersRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** Came on a Wednesday; Friday and Saturday are the weekend. */
    public function testTheWeekendAndTheDayItCameAreNotCounted(): void
    {
        $this->waitingSince('2026-12-02 08:00:00');
        self::assertSame(0, $this->lateOn('2026-12-07 23:00'), 'Thursday, Sunday and Monday are its three days.');
        self::assertSame(1, $this->lateOn('2026-12-08 00:01'));
        self::assertSame(2, $this->lateOn('2026-12-09 12:00'));
        $this->set(SettingsRegistry::DOCUMENTS_ANSWER_DAYS, '5');
        self::assertSame(0, $this->lateOn('2026-12-09 12:00'));
        $this->set(SettingsRegistry::DOCUMENTS_ANSWER_DAYS, '0');
        self::assertSame(0, $this->lateOn('2027-02-01 12:00'), 'Turned off.');
    }

    public function testTheStepsOwnDaysComeFirst(): void
    {
        $this->waitingSince('2026-12-02 08:00:00');
        $this->flow->pdo->exec('UPDATE document_route_steps SET answer_days = 1 WHERE position = 1');
        self::assertSame(1, $this->lateOn('2026-12-06 12:00'));
        // Also in a workspace that turned its own off.
        $this->set(SettingsRegistry::DOCUMENTS_ANSWER_DAYS, '0');
        self::assertSame(1, $this->lateOn('2026-12-06 12:00'));
        self::assertGreaterThan(0, $this->run_('2026-12-06 10:00'));
    }

    public function testWaitingForAnOpinionIsNotTheirTimeUntilThatIsLateItself(): void
    {
        $route = $this->waitingSince('2026-12-02 08:00:00');
        $step = $this->flow->count('SELECT step_id FROM document_route_recipients WHERE closed_by_event_id IS NULL LIMIT 1');
        $ask = $this->flow->pdo->prepare('INSERT INTO route_opinions (tenant_id, route_id, step_id, reviewer_profile_id, requested_at, due_at) VALUES (1, ?, ?, ?, ?, ?)');
        // Two people at the same time are one wait.
        $ask->execute([$route, $step, Flow::REVIEWER, '2026-12-03 08:00:00', '2026-12-09 08:00:00']);
        $ask->execute([$route, $step, Flow::REVIEWER_TWO, '2026-12-06 08:00:00', '2026-12-08 08:00:00']);
        self::assertSame(0, $this->lateOn('2026-12-09 12:00'));
        self::assertSame(0, $this->lateOn('2026-12-13 12:00'), 'Thursday before it, then Thursday and Sunday after.');
        self::assertSame(1, $this->lateOn('2026-12-14 12:00'));
        // Answered early: their time runs again from that day.
        $this->flow->pdo->exec("UPDATE route_opinions SET closed_at = '2026-12-06 09:00:00', closed_reason = 'answered'");
        self::assertSame(1, $this->lateOn('2026-12-09 12:00'));
    }

    public function testEverybodyHearsOnceAndOnlyInTheDaytimeOfAWorkDay(): void
    {
        $this->waitingSince('2026-12-02 08:00:00');
        $this->waitingSince('2026-12-02 09:00:00');
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::MEMBER . ')');
        self::assertSame(0, $this->run_('2026-12-07 12:00'), 'Not late yet.');
        self::assertSame(0, $this->run_('2026-12-08 08:59'), 'Too early in the morning.');
        // Both coordinators have both: one notice each, not two.
        self::assertSame(2, $this->run_('2026-12-08 09:00'));
        self::assertSame(['2 answers are late'], $this->subjects(Flow::COORDINATOR, LateAnswersJob::TYPE));
        self::assertSame(['2 answers are late'], $this->subjects(Flow::COORDINATOR_TWO, LateAnswersJob::TYPE));
        self::assertSame(['2 approvals became late today'], $this->subjects(Flow::MEMBER, LateAnswersJob::TYPE_ADMINISTRATORS));

        $before = $this->flow->count('SELECT COUNT(*) FROM notifications');
        foreach (['2026-12-08 10:00', '2026-12-09 09:00', '2026-12-10 09:00', '2026-12-20 09:00'] as $later) {
            self::assertSame(0, $this->run_($later));
        }
        self::assertSame($before, $this->flow->count('SELECT COUNT(*) FROM notifications'), 'Never again.');
    }

    public function testNobodyHearsOfWhatHasBeenLateForLong(): void
    {
        $this->set(SettingsRegistry::DOCUMENTS_ANSWER_DAYS, '0');
        $this->waitingSince('2026-11-02 08:00:00');
        self::assertSame(0, $this->run_('2026-12-08 09:00'));
        $this->set(SettingsRegistry::DOCUMENTS_ANSWER_DAYS, '3');
        self::assertSame(0, $this->run_('2026-12-08 10:00'));
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM notifications WHERE type LIKE 'document.routing.late%'"));
        self::assertGreaterThan(20, $this->lateOn('2026-12-08 10:00'), 'The page still says so.');
    }

    /** What waits when the update comes is late on the page, and nobody hears of it. */
    public function testTheUpdateSendsNothingAboutWhatAlreadyWaits(): void
    {
        $db = Database::withFactory(fn (): PDO => $this->flow->pdo);
        $this->waitingSince('2026-12-02 08:00:00');
        AddAnswerDaysToRouteSteps::down($db);
        AddAnswerDaysToRouteSteps::down($db);
        AddAnswerDaysToRouteSteps::up($db);
        // One that stopped half way is run again, and marks the rest.
        $this->flow->pdo->exec('UPDATE document_route_recipients SET late_told_at = NULL');
        AddAnswerDaysToRouteSteps::up($db);
        self::assertSame(1, $this->lateOn('2026-12-08 09:00'));
        self::assertSame(0, $this->run_('2026-12-08 09:00'));
        $this->waitingSince('2026-12-03 08:00:00');
        self::assertSame(2, $this->run_('2026-12-09 09:00'), 'What came after it is told of.');
    }

    public function testTheirStandInHearsInstead(): void
    {
        $this->waitingSince('2026-12-02 08:00:00');
        $today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        self::assertIsArray((new AwayService($this->flow->pdo))->start(Flow::TENANT, Flow::COORDINATOR, Flow::MEMBER, $today->format('Y-m-d'), $today->modify('+3 days')->format('Y-m-d'), [AwayService::FLOWS], null));
        // Whoever sent it stands in for the other one, and must not answer it: they hear themselves.
        self::assertIsArray((new AwayService($this->flow->pdo))->start(Flow::TENANT, Flow::COORDINATOR_TWO, Flow::APPLICANT, $today->format('Y-m-d'), $today->modify('+3 days')->format('Y-m-d'), [AwayService::FLOWS], null));
        $this->run_('2026-12-08 09:00');
        self::assertCount(1, $this->subjects(Flow::COORDINATOR_TWO, LateAnswersJob::TYPE));
        self::assertSame([], $this->subjects(Flow::APPLICANT, LateAnswersJob::TYPE));
        self::assertCount(1, $this->subjects(Flow::MEMBER, LateAnswersJob::TYPE));
        self::assertSame([], $this->subjects(Flow::COORDINATOR, LateAnswersJob::TYPE));
    }

    /** Given to somebody else, the time starts again, and they hear once in their turn. */
    public function testTheTimeStartsAgainForWhoeverItIsGivenTo(): void
    {
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET rule_kind = 'explicit', rule_config = '{\"profile_ids\": [" . Flow::COORDINATOR . "]}' WHERE position = 1");
        $id = $this->waitingSince('2026-12-02 08:00:00');
        self::assertSame(1, $this->run_('2026-12-08 09:00'));
        $route = $this->flow->routes->findById($id, Flow::TENANT);
        self::assertNotNull($route);
        $item = $this->flow->count('SELECT id FROM document_route_recipients WHERE closed_by_event_id IS NULL');
        $this->flow->router->handOver(Flow::TENANT, Flow::HEAD, $route, $item, Flow::MEMBER, 'On leave');
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '2026-12-08 10:00:00' WHERE closed_by_event_id IS NULL");
        self::assertSame(0, $this->lateOn('2026-12-13 12:00'));
        self::assertSame(1, $this->run_('2026-12-14 12:00'));
        self::assertCount(1, $this->subjects(Flow::MEMBER, LateAnswersJob::TYPE));
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null);
    }

    /** A page of 500 costs the same few queries as a page of one. */
    public function testFiveThousandCostAFewQueriesAPage(): void
    {
        $this->waitingSince('2026-12-02 08:00:00');
        $this->many(4998);
        // Also while somebody stands in for the person who has them all.
        $today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        self::assertIsArray((new AwayService($this->flow->pdo))->start(Flow::TENANT, Flow::COORDINATOR, Flow::MEMBER, $today->format('Y-m-d'), $today->modify('+3 days')->format('Y-m-d'), [AwayService::FLOWS], null));
        self::assertSame(5000, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL'));

        $asked = [];
        $pdo = $this->flow->pdo;
        $counting = $this->createStub(PDO::class);
        $counting->method('getAttribute')->willReturnCallback($pdo->getAttribute(...));
        $counting->method('inTransaction')->willReturnCallback($pdo->inTransaction(...));
        $counting->method('query')->willReturnCallback(static function (string $sql) use ($pdo, &$asked): \PDOStatement|false {
            $asked[] = $sql;

            return $pdo->query($sql);
        });
        $counting->method('prepare')->willReturnCallback(static function (string $sql) use ($pdo, &$asked): \PDOStatement|false {
            $asked[] = $sql;

            return $pdo->prepare($sql);
        });
        self::assertSame(2, $this->run_('2026-12-08 09:00', $counting));
        self::assertSame(['4999 answers are late'], $this->subjects(Flow::MEMBER, LateAnswersJob::TYPE));
        self::assertSame(5000, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE late_told_at IS NOT NULL'));
        // Eleven pages of at most 500, the last one empty.
        self::assertLessThan(120, count($asked), 'Not one query per item.');
        self::assertSame(2, $this->flow->count("SELECT COUNT(*) FROM notifications WHERE type = '" . LateAnswersJob::TYPE . "'"));
    }

    public function testTheWorkerKnowsIt(): void
    {
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->flow->pdo, new TransportRegistry());
        self::assertInstanceOf(LateAnswersJob::class, $registry->get(LateAnswersJob::NAME));
    }

    /** One more waiting item for the first coordinator on copies of the route. */
    private function many(int $count): void
    {
        $this->flow->pdo->beginTransaction();
        $this->flow->pdo->exec("CREATE TEMP TABLE one_to_many AS WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$count}) SELECT i FROM n");
        $route = $this->flow->count('SELECT MAX(id) FROM document_routes');
        $this->flow->pdo->exec("INSERT INTO document_routes (id, tenant_id, document_id, title, created_by, created_at, subject_type, subject_id)
            SELECT {$route} + i, tenant_id, document_id, title, created_by, created_at, subject_type, subject_id FROM document_routes CROSS JOIN one_to_many WHERE id = {$route}");
        $step = $this->flow->count('SELECT MIN(id) FROM document_route_steps');
        $this->flow->pdo->exec("INSERT INTO document_route_recipients (tenant_id, document_id, route_id, step_id, profile_id, created_by_event_id, role, created_at)
            SELECT tenant_id, document_id, {$route} + i, {$step}, profile_id, created_by_event_id, role, created_at FROM document_route_recipients CROSS JOIN one_to_many
             WHERE id = (SELECT MIN(id) FROM document_route_recipients WHERE closed_by_event_id IS NULL)");
        $this->flow->pdo->commit();
    }

    /** @return int the route */
    private function waitingSince(string $at): int
    {
        [, $route] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '{$at}' WHERE closed_by_event_id IS NULL AND route_id = " . (int) $route['id']);

        return (int) $route['id'];
    }

    private function lateOn(string $at): int
    {
        $rows = $this->flow->pdo->query('SELECT r.id, r.route_id, r.step_id, r.created_at, s.answer_days FROM document_route_recipients r
            JOIN document_route_steps s ON s.id = r.step_id WHERE r.closed_by_event_id IS NULL');
        self::assertNotFalse($rows);
        $late = (new AnswerTime($this->flow->pdo, $this->flow->settings, self::at($at)))->late(Flow::TENANT, array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'route_id' => (int) $row['route_id'], 'step_id' => (int) $row['step_id'], 'created_at' => (string) $row['created_at'],
            'answer_days' => $row['answer_days'] === null ? null : (int) $row['answer_days'],
        ], array_values($rows->fetchAll(PDO::FETCH_ASSOC))));

        return $late === [] ? 0 : max($late);
    }

    private function run_(string $at, ?PDO $pdo = null): int
    {
        return (int) (new LateAnswersJob(
            $pdo ?? $this->flow->pdo,
            $this->flow->settings,
            $this->flow->dispatcher(),
            new WorkspaceRecipients($this->flow->pdo, Flow::roles(false)),
            new DatabaseSharedStore($this->flow->pdo),
            500,
            self::at($at),
        ))->handle([])['told'];
    }

    /** @return \Closure(): DateTimeImmutable */
    private static function at(string $at): \Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    private function set(string $key, string $value): void
    {
        $this->flow->settings->setTenant(Flow::TENANT, $key, $value);
    }

    /** @return list<string> */
    private function subjects(int $profileId, string $type): array
    {
        return array_values(array_map(
            static fn (array $one): string => $one['subject'],
            array_filter($this->flow->notices(), static fn (array $one): bool => $one['to'] === $profileId && $one['type'] === $type),
        ));
    }
}
