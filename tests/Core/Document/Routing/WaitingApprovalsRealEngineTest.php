<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\WaitingApprovalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteReminder;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2133: everything that waits for an approval, worst first, and a reminder.
 */
final class WaitingApprovalsRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::MEMBER . ')');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWorstFirst(): void
    {
        $old = $this->send('Old', '-20 days');
        $late = $this->send('Late', '-60 days');
        $new = $this->send('New', '-1 hour');
        $stuck = $this->send('Stuck', '-2 hours');
        $this->forward($stuck);
        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = " . Flow::HEAD);
        $this->flow->pdo->exec("UPDATE document_route_steps SET answer_days = 90 WHERE route_id = {$new}");

        $body = $this->read(Flow::MEMBER);
        self::assertSame([$stuck, $late, $old, $new], array_column($body['data'], 'route_id'));
        self::assertSame([true, false, false, false], array_column($body['data'], 'stuck'));
        self::assertSame([4, 2, 1, false], [$body['pagination']['total'], $body['late'], $body['stuck'], $body['too_many']]);
        self::assertGreaterThan($body['data'][2]['late_by'], $body['data'][1]['late_by']);
        self::assertSame([true, false], [$body['data'][0]['can_move'], $body['data'][0]['can_end']]);
        self::assertSame(['Coordinator', 2], [$body['data'][1]['stage'], $body['data'][1]['people_total']]);
        self::assertSame([Flow::COORDINATOR, Flow::COORDINATOR_TWO], $this->sorted(array_column($body['data'][1]['people'], 'profile_id')));
        self::assertSame([true, true], [$body['data'][1]['people'][0]['can_remind'], $body['data'][1]['people'][0]['can_hand_over']]);

        self::assertSame([$late, $old], array_column($this->read(Flow::MEMBER, '?late=1')['data'], 'route_id'));
        self::assertSame([$stuck], array_column($this->read(Flow::MEMBER, '?person=' . Flow::HEAD)['data'], 'route_id'));
    }

    /** What was answered, withdrawn or is back with a sender who is there waits for nobody's approval. */
    public function testOnlyWhatWaitsForAnApproval(): void
    {
        $back = $this->send('Back', '-1 hour');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route($back), RouteAction::SENT_BACK, 'Add the budget.');
        $gone = $this->send('Withdrawn', '-1 hour');
        $this->flow->pdo->exec('UPDATE form_submissions SET withdrawn_at = NOW() WHERE id = ' . (int) $this->route($gone)['subject_id']);
        self::assertSame([], $this->read(Flow::MEMBER)['data']);

        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = " . Flow::APPLICANT);
        $one = $this->read(Flow::MEMBER)['data'];
        self::assertSame([$back], array_column($one, 'route_id'));
        self::assertSame([true, true, true, true], [$one[0]['stuck'], $one[0]['sent_back'], $one[0]['can_move'], $one[0]['can_end']]);
    }

    public function testWhoSeesItAndWhoseTitles(): void
    {
        $this->send('Secret plan', '-1 hour');
        self::assertSame(403, $this->list(Flow::REVIEWER)->getStatusCode(), 'Not somebody who looks after approvals.');
        // An owner who may not read answers: everything but what it is.
        $hidden = $this->read(Flow::MEMBER)['data'][0];
        self::assertNull($hidden['title']);
        self::assertNull($hidden['subject_id']);
        self::assertStringNotContainsString('Secret', $this->list(Flow::MEMBER)->getBody());
        // And a search doesn't tell either.
        $searched = $this->read(Flow::MEMBER, '?q=secret');
        self::assertSame([[], 0, false], [$searched['data'], $searched['pagination']['total'], $searched['too_many']]);
        self::assertCount(1, $this->read(Flow::MEMBER, '?q=' . rawurlencode('coordinator'))['data'], 'A name finds it.');

        $reads = $this->read(Flow::REVIEWER, '?q=SECRET', self::holds(CorePermissions::FORMS_MANAGE, CorePermissions::FORMS_READ))['data'];
        self::assertStringContainsString('Secret plan', $reads[0]['title']);
        // Somebody who looks after everything but forms sees no form at all.
        self::assertSame([], $this->read(Flow::REVIEWER, '', self::holds(CorePermissions::SETTINGS_WRITE, CorePermissions::FORMS_READ))['data']);
    }

    /** An AI app reads what its person may, as far as it was allowed, and does nothing. */
    public function testAnAiAppReadsAndDoesNothing(): void
    {
        $route = $this->send('Plan', '-1 hour');
        $roles = self::holds(CorePermissions::FORMS_MANAGE, CorePermissions::FORMS_READ);
        $app = fn (string ...$scope): object => (object) ['profile_id' => Flow::REVIEWER, 'type' => 'mcp', 'scope' => $scope];
        self::assertSame(403, $this->list(Flow::REVIEWER, '', $roles, $app(CorePermissions::TASKS_READ))->getStatusCode());
        $one = Flow::body($this->list(Flow::REVIEWER, '', $roles, $app(CorePermissions::FORMS_MANAGE)))['data'][0];
        self::assertNull($one['title'], 'It was not allowed to read answers.');
        $one = Flow::body($this->list(Flow::REVIEWER, '', $roles, $app(CorePermissions::FORMS_MANAGE, CorePermissions::FORMS_READ)))['data'][0];
        self::assertNotNull($one['title']);
        self::assertSame([false, false], [$one['people'][0]['can_remind'], $one['people'][0]['can_hand_over']]);

        $request = Flow::request('POST', '/api/routes/1/remind', Flow::REVIEWER, ['item_id' => $one['people'][0]['item_id']]);
        $request->user = $app(CorePermissions::FORMS_MANAGE, CorePermissions::FORMS_READ);
        self::assertSame(403, $this->api($roles)->remind($request, ['routeId' => (string) $route])->getStatusCode());
        self::assertSame([], $this->flow->notices());
    }

    public function testAReminderOnceADay(): void
    {
        $route = $this->send('Plan', '-1 hour');
        $item = $this->item($route, Flow::COORDINATOR);
        self::assertSame(404, $this->remind($route, $item, Flow::REVIEWER)->getStatusCode(), 'Nothing to them.');
        $answer = $this->remind($route, $item);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());
        self::assertFalse(Flow::body($answer)['data']['stands_in']);
        self::assertSame([[RouteReminder::TYPE, Flow::COORDINATOR]], array_map(static fn (array $one): array => [$one['type'], $one['to']], $this->flow->notices()));
        // By anybody, and only for this one person.
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::REVIEWER . ')');
        self::assertSame(409, $this->remind($route, $item, Flow::REVIEWER)->getStatusCode());
        self::assertSame(200, $this->remind($route, $this->item($route, Flow::COORDINATOR_TWO))->getStatusCode());
        self::assertCount(2, $this->flow->notices());
    }

    public function testAReminderThatMakesNoSense(): void
    {
        $route = $this->send('Plan', '-1 hour');
        $other = $this->send('Other', '-1 hour');
        $item = $this->item($route, Flow::COORDINATOR);
        self::assertSame(422, $this->remind($route, 'x')->getStatusCode());
        self::assertSame(404, $this->remind($other, $item)->getStatusCode(), 'On another route.');
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::COORDINATOR . ')');
        self::assertSame(422, $this->remind($route, $item, Flow::COORDINATOR)->getStatusCode(), 'It waits for them.');
        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = " . Flow::COORDINATOR_TWO);
        self::assertSame(422, $this->remind($route, $this->item($route, Flow::COORDINATOR_TWO))->getStatusCode(), 'They would not read it.');
        $this->forward($route);
        self::assertSame(409, $this->remind($route, $item)->getStatusCode(), 'Answered.');
        self::assertSame([], $this->flow->notices());
    }

    public function testWhoeverStandsInIsRemindedUnlessTheySentIt(): void
    {
        $route = $this->send('Plan', '-1 hour');
        $this->away(Flow::COORDINATOR, Flow::REVIEWER_TWO);
        $this->away(Flow::COORDINATOR_TWO, Flow::APPLICANT);
        $people = array_column($this->read(Flow::MEMBER)['data'][0]['people'], 'stand_in', 'profile_id');
        self::assertStringContainsString('Reviewer', (string) $people[Flow::COORDINATOR]);
        self::assertNull($people[Flow::COORDINATOR_TWO], 'Whoever sent it answers for nobody.');
        self::assertTrue(Flow::body($this->remind($route, $this->item($route, Flow::COORDINATOR)))['data']['stands_in']);
        self::assertFalse(Flow::body($this->remind($route, $this->item($route, Flow::COORDINATOR_TWO)))['data']['stands_in']);
        self::assertSame([Flow::REVIEWER_TWO, Flow::COORDINATOR_TWO], array_column($this->flow->notices(), 'to'));
    }

    /** 5,000 waiting: a page of 50 costs what a page of one does, plus the check of each title. */
    public function testFiveThousandCostNoMoreQueries(): void
    {
        $this->send('Plan', '-20 days');
        $few = $this->queries($this->list(...));
        $this->many(4999);
        $many = $this->queries($this->list(...));
        $body = $this->read(Flow::MEMBER);
        self::assertSame([5000, 50], [$body['pagination']['total'], count($body['data'])]);
        self::assertCount(50, $this->read(Flow::MEMBER, '?page=100')['data']);
        self::assertSame([], $this->read(Flow::MEMBER, '?page=101')['data']);
        self::assertLessThanOrEqual($few + 49 * 6, $many);
        self::assertLessThan(400, $many);
    }

    /** @param \Closure(int, string, ?RoleChecker, ?object, ?PDO): Response $list */
    private function queries(\Closure $list): int
    {
        $count = 0;
        $pdo = $this->flow->pdo;
        $counting = $this->createStub(PDO::class);
        $counting->method('getAttribute')->willReturnCallback($pdo->getAttribute(...));
        $counting->method('inTransaction')->willReturnCallback($pdo->inTransaction(...));
        $counting->method('query')->willReturnCallback(static function (string $sql) use ($pdo, &$count): \PDOStatement|false {
            $count++;

            return $pdo->query($sql);
        });
        $counting->method('prepare')->willReturnCallback(static function (string $sql) use ($pdo, &$count): \PDOStatement|false {
            $count++;

            return $pdo->prepare($sql);
        });
        self::assertSame(200, $list(Flow::MEMBER, '', null, null, $counting)->getStatusCode());

        return $count;
    }

    private function many(int $count): void
    {
        $pdo = $this->flow->pdo;
        $pdo->beginTransaction();
        $pdo->exec("CREATE TEMP TABLE one_to_many AS WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$count}) SELECT i FROM n");
        $route = $this->flow->count('SELECT MAX(id) FROM document_routes');
        $pdo->exec("INSERT INTO document_routes (id, tenant_id, document_id, title, created_by, created_at, subject_type, subject_id)
            SELECT {$route} + i, tenant_id, document_id, title, created_by, created_at, subject_type, subject_id FROM document_routes CROSS JOIN one_to_many WHERE id = {$route}");
        $step = $this->flow->count('SELECT MIN(id) FROM document_route_steps');
        $pdo->exec("INSERT INTO document_route_recipients (tenant_id, document_id, route_id, step_id, profile_id, created_by_event_id, role, created_at)
            SELECT tenant_id, document_id, {$route} + i, {$step}, profile_id, created_by_event_id, role, created_at FROM document_route_recipients CROSS JOIN one_to_many
             WHERE id = (SELECT MIN(id) FROM document_route_recipients WHERE closed_by_event_id IS NULL)");
        $pdo->commit();
    }

    /** @return int the route */
    private function send(string $title, string $when): int
    {
        [, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $at = (new DateTimeImmutable($when, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '{$at}' WHERE route_id = {$id}");
        $this->flow->pdo->exec("UPDATE document_routes SET title = '{$title}' WHERE id = {$id}");

        return $id;
    }

    private function forward(int $route): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route($route), RouteAction::FORWARDED, null);
    }

    /** @return array<string, mixed> */
    private function route(int $id): array
    {
        return $this->flow->routes->findById($id, Flow::TENANT) ?? throw new \LogicException('no route');
    }

    private function item(int $route, int $holder): int
    {
        return $this->flow->count("SELECT id FROM document_route_recipients WHERE closed_by_event_id IS NULL AND route_id = {$route} AND profile_id = {$holder}");
    }

    private function away(int $profileId, int $standIn): void
    {
        $today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        self::assertIsArray((new AwayService($this->flow->pdo))->start(Flow::TENANT, $profileId, $standIn, $today->format('Y-m-d'), $today->modify('+3 days')->format('Y-m-d'), [AwayService::FLOWS], null));
    }

    private function remind(int $route, mixed $item, int $by = Flow::MEMBER): Response
    {
        return $this->api()->remind(Flow::request('POST', "/api/routes/{$route}/remind", $by, ['item_id' => $item]), ['routeId' => (string) $route]);
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>
     */
    private function read(int $by, string $query = '', ?RoleChecker $roles = null): array
    {
        $answer = $this->list($by, $query, $roles);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());

        return Flow::body($answer);
    }

    private function list(int $by, string $query = '', ?RoleChecker $roles = null, ?object $user = null, ?PDO $pdo = null): Response
    {
        $request = Flow::request('GET', '/api/routes/waiting' . $query, $by);
        $request->user = $user ?? $request->user;

        return $this->api($roles, $pdo)->list($request);
    }

    private function api(?RoleChecker $roles = null, ?PDO $pdo = null): WaitingApprovalsApiHandler
    {
        $roles ??= Flow::roles(false);

        return new WaitingApprovalsApiHandler(
            $pdo ?? $this->flow->pdo,
            $roles,
            $this->flow->routesApi(false, $roles, $pdo),
            $this->flow->router,
            $this->flow->settings,
            new RouteReminder($this->flow->pdo, $this->flow->dispatcher(), $this->flow->settings),
            new DatabaseSharedStore($this->flow->pdo),
        );
    }

    private static function holds(string ...$permissions): RoleChecker
    {
        return new class (array_values($permissions)) extends RoleChecker {
            /** @param list<string> $held */
            public function __construct(private readonly array $held)
            {
            }

            public function hasPermissionForProfile(int $profileId, string $permission, int $tenantId, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return in_array($permission, $this->held, true);
            }
        };
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
