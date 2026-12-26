<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\HandedOverNotice;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteApprovals;
use Whity\Core\Document\Routing\RouteQuorum;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2133: an administrator moves what one person still has to somebody else.
 */
final class HandOverRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings))->subscribe($this->flow->hooks);
        (new HandedOverNotice($this->flow->pdo, $this->flow->dispatcher(), $this->flow->settings, new WorkspaceRecipients($this->flow->pdo, Flow::roles(true))))->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testItGoesToThemAndEverybodyConcernedHearsOnce(): void
    {
        $route = $this->withHead();
        $this->clearNotices();
        $item = $this->item($route, Flow::HEAD);

        self::assertSame(422, $this->move($route, $item, Flow::MEMBER, ' ')->getStatusCode(), 'It needs a reason.');
        self::assertSame(200, $this->move($route, $item, Flow::MEMBER, 'Lina is in the hospital')->getStatusCode());
        self::assertSame(422, $this->move($route, $item, Flow::REVIEWER, 'Again')->getStatusCode(), 'She has nothing left to move.');

        self::assertFalse($this->flow->holds($route, Flow::HEAD));
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));
        self::assertSame([
            [Flow::APPLICANT, HandedOverNotice::TYPE_NOW_WITH],
            [Flow::HEAD, HandedOverNotice::TYPE_MOVED_AWAY],
            [Flow::MEMBER, RoutingNotifications::TYPE_AWAITING],
        ], $this->told());
        foreach ($this->texts() as $text) {
            self::assertStringNotContainsString('hospital', $text, 'The reason is on the record only.');
        }
        self::assertStringNotContainsString('Zaid', $this->texts()[Flow::APPLICANT], 'Whoever sent a form does not read who reviews it.');

        $entry = $this->entry($route, RouteAction::HANDED_ON);
        self::assertSame(
            [Flow::COORDINATOR, 'Lina is in the hospital', [Flow::MEMBER], [Flow::HEAD]],
            [$entry['actor_profile_id'], $entry['note'], $entry['asked_profile_ids'], $entry['moved_from_profile_ids']],
        );

        $this->assertRefused('moved to somebody else', fn () => $this->approve($route, Flow::HEAD));
        $this->approve($route, Flow::MEMBER);
        self::assertSame([['Member Zaid', false]], $this->approvals($route));
        self::assertFalse($this->entry($route, RouteAction::ACKNOWLEDGED)['took_over']);
    }

    public function testTheSenderReadsTheNameWhereReviewersAreShown(): void
    {
        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES, 'true');
        $route = $this->withHead();
        $this->clearNotices();
        $this->move($route, $this->item($route, Flow::HEAD), Flow::MEMBER, 'On leave');
        self::assertStringContainsString('It is with Member Zaid now.', $this->texts()[Flow::APPLICANT]);
    }

    /** Allowed with a reason, and seen by the sender, the other administrators and whoever reads the approval. */
    public function testMovingItToOneselfIsSeenByEverybody(): void
    {
        $route = $this->withHead();
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::MEMBER . '), (1, ' . Flow::REVIEWER . ')');
        $this->clearNotices();
        self::assertSame(200, $this->move($route, $this->item($route, Flow::HEAD), Flow::MEMBER, 'Lina is away', Flow::MEMBER)->getStatusCode());

        $told = $this->told();
        self::assertContains([Flow::APPLICANT, HandedOverNotice::TYPE_NOW_WITH], $told);
        self::assertContains([Flow::HEAD, HandedOverNotice::TYPE_MOVED_AWAY], $told);
        self::assertContains([Flow::REVIEWER, HandedOverNotice::TYPE_TOOK_OVER], $told);
        self::assertSame([], array_filter($told, static fn (array $one): bool => $one[0] === Flow::MEMBER), 'They know already.');
        self::assertSame(count($told), count(array_unique($told, SORT_REGULAR)), 'Once each.');
        self::assertStringContainsString('An administrator moved this to themselves', $this->texts()[Flow::APPLICANT]);

        $this->approve($route, Flow::MEMBER);
        self::assertSame([['Member Zaid', true]], $this->approvals($route));
        self::assertTrue($this->entry($route, RouteAction::ACKNOWLEDGED)['took_over']);
        $approvals = new RouteApprovals($this->flow->pdo);
        self::assertSame('Member Zaid (moved this approval to themselves)', $approvals->values(Flow::TENANT, (int) $route['id'], false)['route.approvals.1.name']);
        self::assertSame('Member Zaid (نقل الموافقة إلى نفسه)', $approvals->values(Flow::TENANT, (int) $route['id'], true)['route.approvals.1.name']);
    }

    /** The same for a step nobody can answer: with a reason, seen by the people involved, and never one's own request. */
    public function testAnAdministratorTakesAStepNobodyCanAnswer(): void
    {
        $route = $this->withHead();
        $item = $this->item($route, Flow::HEAD);
        $step = $this->step($item);
        foreach ([Flow::MEMBER, Flow::REVIEWER, Flow::APPLICANT] as $owner) {
            $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . $owner . ')');
        }
        $take = fn (int $by, string $reason): Response => $this->flow->routesApi(true)->moveTo(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/move-to', $by, ['step_id' => $step, 'profile_id' => $by, 'reason' => $reason]),
            ['routeId' => (string) $route['id']],
        );
        self::assertSame(422, $take(Flow::MEMBER, 'I do it')->getStatusCode(), 'Somebody can answer.');
        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . Flow::HEAD);
        $this->clearNotices();

        self::assertSame(422, $take(Flow::MEMBER, ' ')->getStatusCode(), 'It needs a reason.');
        self::assertSame(422, $take(Flow::APPLICANT, 'I am the owner')->getStatusCode(), 'Never what they sent themselves.');
        self::assertSame(422, $take(Flow::COORDINATOR, 'I know it')->getStatusCode(), 'They dealt with an earlier step.');
        self::assertSame([], $this->told());

        self::assertSame(200, $take(Flow::MEMBER, 'Lina has left')->getStatusCode());
        $told = $this->told();
        self::assertContains([Flow::APPLICANT, HandedOverNotice::TYPE_NOW_WITH], $told);
        self::assertContains([Flow::REVIEWER, HandedOverNotice::TYPE_TOOK_OVER], $told);
        self::assertSame([], array_filter($told, static fn (array $one): bool => in_array($one[0], [Flow::MEMBER, Flow::HEAD], true)), 'They know already, or have left.');
        self::assertSame(count($told), count(array_unique($told, SORT_REGULAR)), 'Once each.');
        foreach ($this->texts() as $text) {
            self::assertStringNotContainsString('has left', $text, 'The reason is on the record only.');
        }
        $entry = $this->entry($route, RouteAction::HANDED_ON);
        self::assertSame([Flow::MEMBER, 'Lina has left', [Flow::MEMBER]], [$entry['actor_profile_id'], $entry['note'], $entry['asked_profile_ids']]);

        $this->approve($route, Flow::MEMBER);
        self::assertSame([['Member Zaid', true]], $this->approvals($route));
        self::assertTrue($this->entry($route, RouteAction::ACKNOWLEDGED)['took_over']);
    }

    public function testNeverToWhoeverSentItOrStandsBesideThem(): void
    {
        $route = $this->withHead();
        $item = $this->item($route, Flow::HEAD);
        // Whoever sent it, had a step of it before, is somewhere else, or is nobody.
        foreach ([Flow::APPLICANT, Flow::COORDINATOR, Flow::HEAD, Flow::STRANGER, 999] as $never) {
            self::assertSame(422, $this->move($route, $item, $never, 'On leave')->getStatusCode(), (string) $never);
        }

        // The sender stands in for them, so the sender would answer it.
        $this->away(Flow::MEMBER, Flow::APPLICANT);
        self::assertSame(422, $this->move($route, $item, Flow::MEMBER, 'On leave')->getStatusCode());
        // They stand in for the sender.
        $this->away(Flow::APPLICANT, Flow::REVIEWER);
        self::assertSame(422, $this->move($route, $item, Flow::REVIEWER, 'On leave')->getStatusCode());
        $offered = array_column(Flow::body($this->choices($route, $item))['data']['people'], 'id');
        self::assertSame([Flow::COORDINATOR_TWO, Flow::REVIEWER_TWO], array_values(array_intersect($offered, [
            Flow::APPLICANT, Flow::COORDINATOR, Flow::COORDINATOR_TWO, Flow::REVIEWER, Flow::REVIEWER_TWO, Flow::HEAD, Flow::MEMBER,
        ])));

        (new AwayService($this->flow->pdo))->end(Flow::TENANT, Flow::MEMBER);
        self::assertSame(200, $this->move($route, $item, Flow::MEMBER, 'On leave')->getStatusCode());
    }

    /** Whoever sent it is an administrator too, and moves it to themselves. */
    public function testNobodyTakesTheirOwnRequest(): void
    {
        $route = $this->withHead();
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::APPLICANT . ')');
        self::assertSame(422, $this->move($route, $this->item($route, Flow::HEAD), Flow::APPLICANT, 'I am the owner', Flow::APPLICANT)->getStatusCode());
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
    }

    /** A mistake is put right: whoever had it gets it back, and it says so twice on the record. */
    public function testItCanBeMovedBack(): void
    {
        $route = $this->withHead();
        $this->move($route, $this->item($route, Flow::HEAD), Flow::REVIEWER, 'Wrong person');
        self::assertSame(200, $this->move($route, $this->item($route, Flow::REVIEWER), Flow::HEAD, 'It was hers')->getStatusCode());
        $this->approve($route, Flow::HEAD);
        self::assertSame([['Head Lina', false]], $this->approvals($route));
    }

    /** Where several must decide, only the one place moves, and as many answers are needed as before. */
    public function testOnlyTheOnePlaceMoves(): void
    {
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET decision_quorum = '" . RouteQuorum::ALL . "' WHERE decision = TRUE");
        $this->flow->pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_HEAD . ' WHERE tenant_id = 1 AND profile_id IN (' . Flow::MEMBER . ', ' . Flow::REVIEWER . ')');
        $route = $this->withHead();
        $this->approve($route, Flow::HEAD);
        $this->move($route, $this->item($route, Flow::MEMBER), Flow::REVIEWER_TWO, 'On leave');
        $this->approve($route, Flow::REVIEWER_TWO);
        self::assertTrue($this->flow->holds($route, Flow::REVIEWER), 'Their answer is still needed.');
        self::assertSame(1, $this->open($route));
        $this->approve($route, Flow::REVIEWER);
        self::assertSame(0, $this->open($route));
        self::assertCount(3, $this->approvals($route));
    }

    /** And whoever sent it on can still take it back, from the new person. */
    public function testItCanStillBeTakenBack(): void
    {
        $route = $this->withHead();
        $this->move($route, $this->item($route, Flow::HEAD), Flow::MEMBER, 'On leave');
        self::assertTrue($this->flow->recipients->whereabouts()->takeBack(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'])['can'] ?? false);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testAnAnswerGivenFirstWins(): void
    {
        $route = $this->withHead();
        $item = $this->item($route, Flow::HEAD);
        $this->approve($route, Flow::HEAD);
        $answer = $this->move($route, $item, Flow::MEMBER, 'On leave');
        self::assertSame(422, $answer->getStatusCode());
        self::assertStringContainsString('answered or moved just now', $answer->getBody());
    }

    /** The step on record is the one the item is at. */
    public function testAnItemIsNotMovedAtAnotherStep(): void
    {
        $route = $this->withHead();
        $item = $this->item($route, Flow::HEAD);
        $move = fn (int $step): Response => $this->flow->routesApi(true)->moveTo(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/move-to', Flow::COORDINATOR, ['step_id' => $step, 'item_id' => $item, 'profile_id' => Flow::MEMBER, 'reason' => 'On leave']),
            ['routeId' => (string) $route['id']],
        );
        $other = $this->flow->count('SELECT MIN(id) FROM document_route_steps WHERE route_id = ' . (int) $route['id']);
        self::assertNotSame($this->step($item), $other);
        foreach ([$other, 999999] as $step) {
            $answer = $move($step);
            self::assertSame(422, $answer->getStatusCode());
            self::assertStringContainsString('not at that step', $answer->getBody());
        }
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        self::assertSame(200, $move($this->step($item))->getStatusCode());
    }

    /** An owner who may not read the item moves it all the same; somebody else is told nothing about it. */
    public function testAnOwnerMovesWhatTheyMayNotRead(): void
    {
        $route = $this->withHead();
        $item = $this->item($route, Flow::HEAD);
        $api = $this->flow->routesApi(false);
        $request = fn (int $by): Request => Flow::request('POST', '/api/routes/1/move-to', $by, ['step_id' => $this->step($item), 'item_id' => $item, 'profile_id' => Flow::MEMBER, 'reason' => 'On leave']);
        self::assertSame(404, $api->moveTo($request(Flow::REVIEWER_TWO), ['routeId' => (string) $route['id']])->getStatusCode());
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::REVIEWER_TWO . ')');
        $where = new Request('GET', '/api/routes/1/where', [], '');
        $where->user = (object) ['profile_id' => Flow::REVIEWER_TWO];
        self::assertSame(404, $api->where($where, ['routeId' => (string) $route['id']])->getStatusCode());
        self::assertSame(200, $api->moveTo($request(Flow::REVIEWER_TWO), ['routeId' => (string) $route['id']])->getStatusCode());
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));
    }

    /** @return array<string, mixed> */
    private function withHead(): array
    {
        [, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        return $route;
    }

    /** @param array<string, mixed> $route */
    private function approve(array $route, int $by): void
    {
        $this->flow->router->act(Flow::TENANT, $by, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
    }

    /** @param array<string, mixed> $route */
    private function item(array $route, int $holder): int
    {
        return $this->flow->count('SELECT id FROM document_route_recipients WHERE closed_by_event_id IS NULL AND route_id = ' . (int) $route['id'] . ' AND profile_id = ' . $holder);
    }

    private function step(int $item): int
    {
        return $this->flow->count('SELECT step_id FROM document_route_recipients WHERE id = ' . $item);
    }

    /** @param array<string, mixed> $route */
    private function open(array $route): int
    {
        return $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL AND route_id = ' . (int) $route['id']);
    }

    /** @param array<string, mixed> $route */
    private function move(array $route, int $item, int $to, string $reason, int $by = Flow::COORDINATOR): Response
    {
        return $this->flow->routesApi(true)->moveTo(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/move-to', $by, ['step_id' => $this->step($item), 'item_id' => $item, 'profile_id' => $to, 'reason' => $reason]),
            ['routeId' => (string) $route['id']],
        );
    }

    /** @param array<string, mixed> $route */
    private function choices(array $route, int $item): Response
    {
        $request = new Request('GET', '/api/routes/' . $route['id'] . '/move-to?item_id=' . $item, [], '');
        $request->user = (object) ['profile_id' => Flow::COORDINATOR];

        return $this->flow->routesApi(true)->moveChoices($request, ['routeId' => (string) $route['id']]);
    }

    private function away(int $profileId, int $standIn): void
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT,
            $profileId,
            $standIn,
            $today->format('Y-m-d'),
            $today->modify('+5 days')->format('Y-m-d'),
            [AwayService::FLOWS],
            null,
        ));
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function entry(array $route, string $action): array
    {
        $found = array_values(array_filter(
            $this->flow->events->listForRoute((int) $route['id'], Flow::TENANT),
            static fn (array $event): bool => $event['action'] === $action,
        ));

        return RoutingPresenter::event($found[0]);
    }

    /**
     * @param array<string, mixed> $route
     * @return list<array{0: string, 1: bool}>
     */
    private function approvals(array $route): array
    {
        return array_map(
            static fn (array $one): array => [$one['name'], $one['took_over']],
            (new RouteApprovals($this->flow->pdo))->forRoute(Flow::TENANT, (int) $route['id']),
        );
    }

    private function clearNotices(): void
    {
        $this->flow->pdo->exec('DELETE FROM notifications');
    }

    /** @return list<array{0: int, 1: string}> */
    private function told(): array
    {
        $rows = $this->flow->pdo->query('SELECT recipient_profile_id, type FROM notifications ORDER BY recipient_profile_id, type');
        self::assertNotFalse($rows);

        return array_map(static fn (array $row): array => [(int) $row['recipient_profile_id'], (string) $row['type']], array_values($rows->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<int, string> */
    private function texts(): array
    {
        $rows = $this->flow->pdo->query('SELECT recipient_profile_id, subject, body FROM notifications ORDER BY id');
        self::assertNotFalse($rows);
        $out = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['recipient_profile_id']] = $row['subject'] . ' ' . $row['body'];
        }

        return $out;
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
