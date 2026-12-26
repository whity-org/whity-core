<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\RoutesApiHandler;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob;
use Whity\Core\Document\Routing\NobodyAtStepNotice;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * WHIT-2132: what was sent back for changes to somebody who has no access any
 * more is given to somebody else, or ended. It used to wait for ever.
 */
final class SentBackToSomebodyGoneRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings))->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAdministratorsAreToldOnceAndSeeWhatTheyCanDo(): void
    {
        [, $route] = $this->sentBack();
        self::assertSame(0, $this->check()['told'], 'Whoever sent it can still change it.');
        self::assertNull($this->where($route)['stuck']);

        $this->access('suspended', Flow::APPLICANT);
        self::assertGreaterThan(0, $this->check()['told']);
        self::assertSame(['told' => 0, 'handed_on' => 0], $this->check());
        $rows = $this->flow->pdo->query("SELECT body, data FROM notifications WHERE type = '" . NobodyAtStepNotice::TYPE . "'");
        self::assertNotFalse($rows);
        $told = $rows->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($told);
        self::assertSame('It was sent back for changes, and whoever sent it has no access any more. Open it and give it to somebody else, or end it.', $told['body']);
        self::assertStringContainsString('أُعيد لتعديله', (string) json_decode((string) $told['data'], true)['bodyAr']);

        $where = $this->where($route);
        self::assertSame([true, true, true, false], [$where['stuck']['sent_back'], $where['stuck']['can_move'], $where['stuck']['can_end'], $where['stuck']['can_take_back']]);
        self::assertSame(['with_author', false], [$where['now']['state'], $where['now']['instead']]);

        $this->access('active', Flow::APPLICANT);
        self::assertNull($this->where($route)['stuck'], 'They are back, and it is theirs again.');
    }

    public function testSomebodyElseChangesItAndSendsItAgain(): void
    {
        [$id, $route] = $this->sentBack();
        self::assertNull($this->flow->submissions->find(Flow::TENANT, $id, Flow::MEMBER));
        $this->access('suspended', Flow::APPLICANT);
        self::assertSame([], $this->flow->router->askAgain(Flow::TENANT, $route, $this->stepOf($route, 1), $this->cohort($route)), 'Never by a rule.');

        self::assertNotContains(Flow::COORDINATOR, $this->choices($route), 'Whoever decides on it never writes it too.');
        self::assertNotContains(Flow::HEAD, $this->choices($route), 'Nor whoever decides later.');
        self::assertSame(422, $this->move($route, Flow::HEAD)->getStatusCode());
        self::assertContains(Flow::MEMBER, $this->choices($route));
        self::assertSame(422, $this->move($route, Flow::COORDINATOR)->getStatusCode());
        self::assertSame(422, $this->move($route, Flow::MEMBER, ' ')->getStatusCode());
        self::assertSame(200, $this->move($route, Flow::MEMBER)->getStatusCode());
        self::assertSame(422, $this->move($route, Flow::REVIEWER)->getStatusCode(), 'Somebody has it now.');

        $entry = $this->entry($route, RouteAction::HANDED_ON);
        self::assertSame([Flow::HEAD, 'Rana left', [Flow::MEMBER]], [$entry['actor_profile_id'], $entry['note'], $entry['asked']]);
        self::assertTrue((bool) $entry['to_author'], 'To change it, not to decide on it.');
        self::assertCount(1, array_filter($this->flow->notices(), static fn (array $n): bool => $n['to'] === Flow::MEMBER));
        $where = $this->where($route);
        self::assertSame([null, ['Member Zaid'], true], [$where['stuck'], $where['now']['people'], $where['now']['instead']]);
        self::assertSame('sent back', $this->state($id));

        $mine = $this->flow->submissions->find(Flow::TENANT, $id, Flow::MEMBER);
        self::assertNotNull($mine);
        self::assertTrue($this->flow->progress->forSubmission(Flow::TENANT, $mine, Flow::MEMBER)['can_resubmit']);
        self::assertStringNotContainsString('Rana left', (string) json_encode($this->flow->progress->forSubmission(Flow::TENANT, $mine, Flow::MEMBER)), 'Why is for the administrators.');
        $this->resubmit($id, Flow::MEMBER, '90');

        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertFalse($this->flow->holds($route, Flow::APPLICANT), 'One answer is enough.');
        $after = $this->flow->submissions->find(Flow::TENANT, $id);
        self::assertNotNull($after);
        self::assertSame([Flow::APPLICANT, '90'], [$after['submitted_by_profile_id'], $after['data']['budget']], 'It stays theirs in the record.');
        self::assertSame(Flow::MEMBER, $this->entry($route, RouteAction::RESUBMITTED)['actor_profile_id']);

        // Sent back again, it goes to whoever wrote it last.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'And the date.');
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));
        $this->resubmit($id, Flow::MEMBER, '80');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        // And they never take over the decision on their own words.
        $this->access('suspended', Flow::HEAD);
        self::assertNotContains(Flow::MEMBER, $this->choices($route, Flow::COORDINATOR));
        $this->access('active', Flow::HEAD);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($id));
    }

    /** WHIT-2139: nor for somebody who is away. Whoever wrote it last sent it too. */
    public function testWhoeverChangedItDoesNotDecideOnItForSomebodyWhoIsAway(): void
    {
        [$id, $route] = $this->sentBack();
        $this->access('suspended', Flow::APPLICANT);
        self::assertSame(200, $this->move($route, Flow::MEMBER)->getStatusCode());
        $this->resubmit($id, Flow::MEMBER, '90');
        foreach ([Flow::MEMBER, Flow::REVIEWER] as $standIn) {
            $this->flow->pdo->exec('DELETE FROM away_periods');
            $this->flow->pdo->prepare(
                "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
            )->execute([Flow::COORDINATOR, $standIn, gmdate('Y-m-d', time() - 2 * 86400), gmdate('Y-m-d', time() + 5 * 86400)]);
            $held = $this->flow->recipients->coveredItems(Flow::TENANT, (int) $route['id'], $standIn);
            self::assertCount($standIn === Flow::REVIEWER ? 1 : 0, $held);
            self::assertSame($standIn === Flow::REVIEWER ? null : Flow::COORDINATOR, $this->flow->recipients->ownRequestHeldBy(Flow::TENANT, (int) $route['id'], $standIn));
        }
        $this->flow->pdo->exec('UPDATE away_periods SET delegate_profile_id = ' . Flow::MEMBER);
        $this->assertRefused('You sent this yourself', fn () => $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null));
    }

    public function testWhoeverComesBackCanStillAnswerFirst(): void
    {
        [$id, $route] = $this->sentBack();
        $this->access('suspended', Flow::APPLICANT);
        self::assertSame(200, $this->move($route, Flow::MEMBER)->getStatusCode());
        $this->access('active', Flow::APPLICANT);
        foreach ([Flow::APPLICANT, Flow::MEMBER] as $who) {
            $mine = $this->flow->submissions->find(Flow::TENANT, $id, $who);
            self::assertTrue($this->flow->progress->forSubmission(Flow::TENANT, $mine ?? [], $who)['can_resubmit']);
        }
        $this->resubmit($id, Flow::APPLICANT, '70');
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertNull($this->flow->submissions->find(Flow::TENANT, $id, Flow::MEMBER), 'They never changed it, so it is not theirs to read now.');
    }

    public function testAnAdministratorEndsIt(): void
    {
        [$id, $route] = $this->sentBack();
        self::assertSame(422, $this->end($route, 'No longer needed')->getStatusCode(), 'Whoever sent it can still change it.');
        $this->access('suspended', Flow::APPLICANT);
        self::assertSame(422, $this->end($route, ' ')->getStatusCode());
        self::assertSame(200, $this->end($route, 'No longer needed')->getStatusCode());
        self::assertSame('withdrawn', $this->state($id));
        $last = $this->entry($route, RouteAction::NOTED);
        self::assertSame([Flow::HEAD, 'No longer needed', true], [$last['actor_profile_id'], $last['note'], (bool) $last['withdrawal']]);
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL'));
        self::assertSame('withdrawn', $this->flow->recipients->whereabouts()->now(Flow::TENANT, [(int) $route['id']])[(int) $route['id']]['state']);
        self::assertSame(422, $this->end($route, 'Again')->getStatusCode());
        self::assertSame(['told' => 0, 'handed_on' => 0], $this->check());
    }

    public function testAStepThatWaitsForNobodyIsNotEnded(): void
    {
        [, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        self::assertFalse($this->where($route)['stuck']['can_end']);
        self::assertSame(422, $this->end($route, 'No')->getStatusCode());
    }

    public function testOnlyAnAdministratorSignedIn(): void
    {
        [, $route] = $this->sentBack();
        $this->access('suspended', Flow::APPLICANT);
        $request = Flow::request('POST', '/api/routes/' . $route['id'] . '/end', Flow::COORDINATOR, ['reason' => 'No']);
        self::assertSame(403, $this->flow->routesApi()->end($request, ['routeId' => (string) $route['id']])->getStatusCode());
        self::assertSame(404, $this->flow->routesApi()->end(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/end', Flow::MEMBER, ['reason' => 'No']),
            ['routeId' => (string) $route['id']],
        )->getStatusCode());
    }

    /** A private person, an AI app and an API key change neither who has it nor whether it goes on. */
    public function testAPrivatePersonAnAppAndAKeyChangeNothing(): void
    {
        [$id, $route] = $this->sentBack();
        $this->access('suspended', Flow::APPLICANT);
        $params = ['routeId' => (string) $route['id']];
        $step = $this->flow->recipients->stuckSteps(Flow::TENANT, (int) $route['id'])[0]['step_id'];
        $try = static function (string $what, array $claims, RoutesApiHandler $may) use ($route, $params, $step): Response {
            $body = $what === 'end' ? ['reason' => 'No'] : ['step_id' => $step, 'profile_id' => Flow::MEMBER, 'reason' => 'They left'];
            $request = Flow::request('POST', '/api/routes/' . $route['id'] . '/' . $what, Flow::COORDINATOR, $body);
            $request->user = (object) ($claims + ['profile_id' => Flow::COORDINATOR]);

            return $what === 'end' ? $may->end($request, $params) : $may->moveTo($request, $params);
        };
        $everything = $this->flow->routesApi(true);

        foreach (['move-to', 'end'] as $what) {
            foreach ([['type' => 'api_key'], ['type' => 'mcp'], ['principal_kind' => McpPrincipal::KIND_AGENT]] as $claims) {
                $said = $try($what, $claims, $everything);
                self::assertSame([403, 'person_only'], [$said->getStatusCode(), Flow::body($said)['details']['code'] ?? Flow::body($said)['code'] ?? null], $what . ' ' . json_encode($claims));
            }
            $app = (object) ['type' => 'mcp', 'profile_id' => Flow::COORDINATOR];
            self::assertSame(403, McpCallerScope::runAs($app, static fn (): Response => $try($what, [], $everything))->getStatusCode(), $what . ' through an AI app');
        }

        // They took part, so they may read the route; that is all.
        $this->flow->pdo->exec("UPDATE roles SET private_set_by = 'admin' WHERE id = " . Flow::ROLE_COORDINATOR);
        foreach (['move-to', 'end'] as $what) {
            self::assertSame(403, $try($what, [], $this->flow->routesApi(false))->getStatusCode(), $what . ' by a private person');
        }

        self::assertTrue($this->flow->holds($route, Flow::APPLICANT));
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertNotSame('withdrawn', $this->state($id));
        self::assertSame(200, $this->end($route, 'No longer needed')->getStatusCode(), 'An administrator can.');
    }

    /** Nobody can send a document again in somebody else's place, so it is only ended: it stands, and is never approved. */
    public function testADocumentIsEndedAndStands(): void
    {
        $this->flow->pdo->exec('INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES (1, \'Letter\', \'Budget letter\', ' . Flow::APPLICANT . ", '2026-01-01 10:00:00')");
        $id = $this->flow->count('SELECT MAX(id) FROM documents');
        $issued = $this->flow->router->issue(Flow::TENANT, Flow::APPLICANT, ['id' => $id], 'Budget letter', [
            ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [Flow::COORDINATOR]], 'label' => 'Coordinator'],
        ]);
        $route = $this->flow->routes->findById((int) ($issued['route']['id'] ?? 0), Flow::TENANT) ?? [];
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'The amount is wrong.');
        $this->access('suspended', Flow::APPLICANT);

        $this->assertRefused('can’t go to them', fn () => $this->flow->router->moveTo(Flow::TENANT, Flow::HEAD, $route, $this->stepOf($route, 1), Flow::MEMBER, 'Rana left'));
        self::assertTrue($this->flow->router->mayEndSentBack(Flow::TENANT, $route));
        $this->flow->router->endSentBack(Flow::TENANT, Flow::HEAD, $route, 'Rana left', static fn (): bool => self::fail('Only a form is withdrawn.'));
        $document = (new DocumentRepository($this->flow->pdo))->findById($id, Flow::TENANT);
        self::assertNull($document['withdrawn_at'] ?? null);
        self::assertNull($this->flow->events->latestVerdictOnRoute((int) $route['id'], Flow::TENANT));
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL'));
    }

    public function testItIsNotSentBackToSomebodyAlreadyGone(): void
    {
        [, $route] = $this->flow->send();
        $this->access('suspended', Flow::APPLICANT);
        $this->assertRefused('has no access here any more', fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'Change it.'));
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sentBack(): array
    {
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'The budget is too high.');
        self::assertSame(RouteRecipientRepository::ROLE_AUTHOR, $this->flow->recipients->findOpenForProfile(Flow::TENANT, (int) $route['id'], Flow::APPLICANT)['role'] ?? null);

        return [$id, $route];
    }

    private function resubmit(int $submissionId, int $by, string $budget): void
    {
        $this->flow->issuer->resubmit(
            Flow::TENANT,
            $by,
            $this->flow->submissions->find(Flow::TENANT, $submissionId, $by) ?? throw new \LogicException('not theirs'),
            $this->flow->fields->listForForm(Flow::TENANT, $this->flow->formId),
            ['subject' => 'Orbit study', 'budget' => $budget],
            null,
        );
    }

    private function access(string $status, int ...$people): void
    {
        $this->flow->pdo->exec("UPDATE memberships SET status = '{$status}' WHERE tenant_id = 1 AND profile_id IN (" . implode(',', $people) . ')');
    }

    /** @return array<string, mixed> */
    private function check(): array
    {
        return (new WaitingForNobodyJob(
            $this->flow->pdo,
            new NobodyAtStepNotice($this->flow->pdo, $this->flow->dispatcher(), new WorkspaceRecipients($this->flow->pdo, Flow::roles(true))),
            new DatabaseSharedStore($this->flow->pdo),
            500,
            fn () => $this->flow->router,
            $this->flow->routes,
        ))->handle([]);
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function where(array $route): array
    {
        $answer = $this->flow->routesApi(true)->where(Flow::request('GET', '/api/routes/' . $route['id'] . '/where', Flow::HEAD), ['routeId' => (string) $route['id']]);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());

        return Flow::body($answer)['data'];
    }

    /**
     * @param array<string, mixed> $route
     * @return list<int>
     */
    private function choices(array $route, int $by = Flow::HEAD): array
    {
        $answer = $this->flow->routesApi(true)->moveChoices(Flow::request('GET', '/api/routes/' . $route['id'] . '/move-to', $by), ['routeId' => (string) $route['id']]);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());

        return array_column(Flow::body($answer)['data']['people'], 'id');
    }

    /** @param array<string, mixed> $route */
    private function move(array $route, int $to, string $reason = 'Rana left'): Response
    {
        return $this->flow->routesApi(true)->moveTo(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/move-to', Flow::HEAD, ['step_id' => $this->stepOf($route, 1), 'profile_id' => $to, 'reason' => $reason]),
            ['routeId' => (string) $route['id']],
        );
    }

    /** @param array<string, mixed> $route */
    private function end(array $route, string $reason): Response
    {
        return $this->flow->routesApi(true)->end(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/end', Flow::HEAD, ['reason' => $reason]),
            ['routeId' => (string) $route['id']],
        );
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed> The newest of its kind.
     */
    private function entry(array $route, string $action): array
    {
        $all = array_filter($this->flow->events->listForRoute((int) $route['id'], Flow::TENANT), static fn (array $event): bool => $event['action'] === $action);

        return end($all) ?: [];
    }

    /** @param array<string, mixed> $route */
    private function stepOf(array $route, int $position): int
    {
        return $this->flow->count('SELECT id FROM document_route_steps WHERE route_id = ' . (int) $route['id'] . " AND position = {$position}");
    }

    /** @param array<string, mixed> $route */
    private function cohort(array $route): int
    {
        return $this->flow->count('SELECT MAX(created_by_event_id) FROM document_route_recipients WHERE route_id = ' . (int) $route['id']);
    }

    private function state(int $submissionId): string
    {
        return (string) ($this->flow->submissions->find(Flow::TENANT, $submissionId)['state'] ?? '');
    }

    private function assertRefused(string $because, \Closure $work): void
    {
        try {
            $work();
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString($because, $e->clientMessage);

            return;
        }
        self::fail('Not refused: ' . $because);
    }
}
