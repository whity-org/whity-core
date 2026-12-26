<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use Database\Migrations\AddRouteHandedOn;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\RoutesApiHandler;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentState;
use Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob;
use Whity\Core\Document\Routing\NobodyAtStepNotice;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteQuorum;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * WHIT-2118: a step whose people all lost their access goes to whoever its rule
 * names now, or to whoever an administrator chooses.
 */
final class StuckStepRealEngineTest extends TestCase
{
    use TwoConnections;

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

    public function testItGoesToWhoeverHoldsTheRoleNow(): void
    {
        [$id, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        self::assertSame(0, $this->check()['handed_on'], 'One of the two can still answer.');

        $this->access('suspended', Flow::COORDINATOR_TWO);
        self::assertSame(['told' => 0, 'handed_on' => 1], $this->check());
        self::assertSame(['told' => 0, 'handed_on' => 0], $this->check());
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));

        $entry = $this->entries($route, RouteAction::HANDED_ON)[0];
        self::assertSame([null, null, [Flow::MEMBER]], [$entry['actor_profile_id'], $entry['note'], $entry['asked']]);
        self::assertCount(1, array_filter($this->flow->notices(), static fn (array $n): bool => $n['to'] === Flow::MEMBER));
        $now = $this->flow->recipients->whereabouts()->now(Flow::TENANT, [(int) $route['id']])[(int) $route['id']];
        self::assertSame([['Member Zaid'], $entry['occurred_at']], [$now['people'], $now['since']]);

        // They go on with it, and whoever comes back sees that it is done.
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null);
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        $this->access('active', Flow::COORDINATOR);
        self::assertFalse($this->flow->holds($route, Flow::COORDINATOR));
        $this->assertRefused('Member Zaid', fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null));
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($id));
    }

    public function testWhoeverComesBackFirstDecidesForBoth(): void
    {
        [, $route] = $this->flow->send();
        $this->leaveCoordinatorsTo(Flow::MEMBER);
        $this->access('active', Flow::COORDINATOR);
        self::assertSame(0, $this->check()['handed_on']);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL'));
    }

    /** Where everybody at a step passes it on for themselves, one of the two is still enough. */
    public function testOneOfTheTwoIsEnoughWhereEveryoneAnswersForThemselves(): void
    {
        $this->flow->pdo->exec('UPDATE document_route_template_steps SET first_act_closes = FALSE');
        foreach ([[Flow::MEMBER, Flow::COORDINATOR], [Flow::COORDINATOR, Flow::MEMBER]] as [$first, $second]) {
            $this->role(Flow::MEMBER, Flow::ROLE_MEMBER);
            $this->access('active', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
            [, $route] = $this->flow->send();
            $this->leaveCoordinatorsTo(Flow::MEMBER);
            $this->access('active', Flow::COORDINATOR);
            $this->flow->router->act(Flow::TENANT, $first, $route, RouteAction::FORWARDED, null);
            self::assertFalse($this->flow->holds($route, $second));
            self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL AND route_id = ' . (int) $route['id']));
            $this->assertRefused('already decided', fn () => $this->flow->router->act(Flow::TENANT, $second, $route, RouteAction::FORWARDED, null));
        }
    }

    public function testWhatWasDecidedStaysAndAsManyAreNeeded(): void
    {
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET decision_quorum = '" . RouteQuorum::ALL . "' WHERE decision = TRUE");
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('in progress', $this->state($id));

        $this->access('suspended', Flow::MEMBER);
        $this->role(Flow::REVIEWER, Flow::ROLE_HEAD);
        $this->role(Flow::REVIEWER_TWO, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        self::assertFalse($this->flow->holds($route, Flow::HEAD), 'Nobody is asked twice.');
        $this->flow->router->act(Flow::TENANT, Flow::REVIEWER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('in progress', $this->state($id), 'All of them are needed.');

        // Back before the last one answered: with the head's approval, theirs is the last of the first two.
        $this->access('active', Flow::MEMBER);
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($id));
        self::assertFalse($this->flow->holds($route, Flow::REVIEWER_TWO));
        $this->assertRefused('already decided', fn () => $this->flow->router->act(Flow::TENANT, Flow::REVIEWER_TWO, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::REJECTED));
    }

    /** Whoever answered for somebody they stand in for has answered: they are not asked, and don't answer, a second time. */
    public function testNobodysAnswerCountsTwice(): void
    {
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET decision_quorum = '" . RouteQuorum::ALL . "' WHERE decision = TRUE");
        $stands = function (int $for, int $who): void {
            $this->flow->pdo->exec("INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers)
                VALUES (1, {$for}, {$who}, '2020-01-01', '2099-01-01', '[\"flows\"]')");
        };
        $approve = fn (array $route, int $who): array => $this->flow->router->act(Flow::TENANT, $who, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        // Omar approved for the head, then the other head is suspended.
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        $stands(Flow::HEAD, Flow::REVIEWER);
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $approve($route, Flow::REVIEWER);
        $this->access('suspended', Flow::MEMBER);
        $this->role(Flow::REVIEWER, Flow::ROLE_HEAD);
        self::assertSame(0, $this->check()['handed_on']);
        self::assertNotContains(Flow::REVIEWER, array_column($this->get($route, 'move-to', Flow::COORDINATOR)['data']['people'], 'id'));
        $this->assertRefused('can’t go to them', fn () => $this->flow->router->moveTo(Flow::TENANT, Flow::COORDINATOR, $route, $this->stepOf($route, 2), Flow::REVIEWER, 'Away'));
        $this->role(Flow::REVIEWER_TWO, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        self::assertSame('in progress', $this->state($id));
        $approve($route, Flow::REVIEWER_TWO);
        self::assertSame('completed', $this->state($id));

        // The new person answered, and the one who came back had named them as stand-in.
        $this->flow->pdo->exec('DELETE FROM away_periods');
        $this->access('active', Flow::MEMBER);
        foreach ([Flow::REVIEWER, Flow::REVIEWER_TWO, Flow::HEAD] as $who) {
            $this->role($who, Flow::ROLE_MEMBER);
        }
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $stands(Flow::MEMBER, Flow::REVIEWER);
        $this->access('suspended', Flow::MEMBER);
        $this->role(Flow::REVIEWER, Flow::ROLE_HEAD);
        $this->role(Flow::REVIEWER_TWO, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        $approve($route, Flow::REVIEWER);
        $this->access('active', Flow::MEMBER);
        $this->assertRefused('already answered this step yourself', static fn () => $approve($route, Flow::REVIEWER));
        self::assertSame('in progress', $this->state($id));
        $approve($route, Flow::MEMBER);
        self::assertSame('completed', $this->state($id));
    }

    /** Taken back after one of two approvals: never approved, and what was decided stays readable. */
    public function testAHalfApprovedDocumentTakenBackIsNotApproved(): void
    {
        $this->flow->pdo->exec("INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at) VALUES (700, 1, 'Contract', 'Contract', " . Flow::APPLICANT . ", '2026-01-01 10:00:00')");
        $step = static fn (int $role, string $label): array => ['rule_kind' => 'role', 'rule_config' => ['role_id' => $role], 'label' => $label, 'decision' => true];
        $route = $this->flow->router->issue(Flow::TENANT, Flow::APPLICANT, ['id' => 700], 'Contract', [$step(Flow::ROLE_HEAD, 'Head'), $step(Flow::ROLE_REVIEWER, 'Finance')])['route'];
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, 'Good price.', RouteVerdict::APPROVED);
        $this->access('suspended', Flow::REVIEWER, Flow::REVIEWER_TWO);
        $this->flow->router->act(Flow::TENANT, Flow::APPLICANT, $route, RouteAction::TAKEN_BACK, null);

        $document = (new DocumentRepository($this->flow->pdo))->findById(700, Flow::TENANT);
        self::assertNotNull($document);
        self::assertSame([DocumentState::DRAFT, false], [$document['state'], $document['approved']]);
        self::assertNull($this->flow->events->latestVerdictOnRoute((int) $route['id'], Flow::TENANT));
        $said = $this->entries($route, RouteAction::ACKNOWLEDGED)[0];
        self::assertSame([Flow::HEAD, RouteVerdict::APPROVED, 'Good price.'], [$said['actor_profile_id'], $said['verdict'], $said['note']]);
    }

    /** A form that travels as the document it made is withdrawn as a form, never ended as a document. */
    public function testADocumentAFormMadeIsNotTakenBackAsADocument(): void
    {
        [$id] = $this->flow->send();
        $this->flow->pdo->exec("INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at) VALUES (700, 1, 'Contract', 'Contract', " . Flow::APPLICANT . ", '2026-01-01 10:00:00')");
        $this->flow->pdo->exec("UPDATE form_submissions SET document_id = 700 WHERE id = {$id}");
        $route = $this->flow->router->issue(Flow::TENANT, Flow::APPLICANT, ['id' => 700], 'Contract', [
            ['rule_kind' => 'role', 'rule_config' => ['role_id' => Flow::ROLE_HEAD], 'label' => 'Head', 'decision' => true],
        ])['route'];
        $this->access('suspended', Flow::HEAD);
        self::assertFalse($this->flow->router->mayTakeBackStuck(Flow::TENANT, Flow::APPLICANT, $route));
    }

    /** Back to before it: refused while the trail holds the word, and it works once more afterwards. */
    public function testTheMigrationGoesBackOnlyWhileNothingWasHandedOn(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        AddRouteHandedOn::down($db);
        AddRouteHandedOn::up($db);
        $this->flow->send();
        $this->leaveCoordinatorsTo(Flow::MEMBER);
        try {
            AddRouteHandedOn::down($db);
            self::fail('Went back with a word the older trail does not know.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('was handed to somebody else', $e->getMessage());
        }
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE asked_by_event_id IS NOT NULL'));
    }

    /** Two branches that both wait for somebody gone: moving one leaves the other where it can be moved too. */
    public function testTwoStuckBranchesAreMovedOneAfterTheOther(): void
    {
        $this->flow->pdo->exec('UPDATE document_route_template_steps SET first_act_closes = FALSE WHERE position = 1');
        [, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertTrue($this->flow->holds($route, Flow::HEAD) && $this->flow->holds($route, Flow::COORDINATOR_TWO));
        $this->access('suspended', Flow::COORDINATOR_TWO, Flow::HEAD);

        foreach ([[1, Flow::MEMBER], [2, Flow::REVIEWER]] as [$position, $to]) {
            $step = $this->stepOf($route, $position);
            self::assertSame($step, $this->get($route, 'where', Flow::COORDINATOR)['data']['stuck']['step_id'] ?? null);
            $choices = $this->get($route, 'move-to', Flow::COORDINATOR)['data'];
            self::assertSame($step, $choices['step_id']);
            self::assertContains($to, array_column($choices['people'], 'id'));
            $this->flow->router->moveTo(Flow::TENANT, Flow::COORDINATOR, $route, $step, $to, 'They left');
            self::assertTrue($this->flow->holds($route, $to));
        }
        self::assertNull($this->get($route, 'where', Flow::COORDINATOR)['data']['stuck']);
        self::assertTrue($this->flow->holds($route, Flow::MEMBER), 'the first branch is still theirs');
    }

    /** However large the workspace, one answer looks at a bounded number of people, and says there are more. */
    public function testALargeWorkspaceIsNotReadWhole(): void
    {
        [, $route] = $this->named();
        $this->access('suspended', Flow::HEAD);
        $pdo = $this->flow->pdo;
        $pdo->beginTransaction();
        $person = $pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (?, ?, 'x', FALSE, 0, 0, NOW(), NOW())");
        $member = $pdo->prepare("INSERT INTO memberships (id, profile_id, tenant_id, role_id, status, created_at) VALUES (?, ?, 1, ?, 'active', NOW())");
        for ($i = 0; $i < 5000; $i++) {
            $person->execute([10000 + $i, sprintf('Aaron %04d', $i)]);
            $member->execute([10000 + $i, 10000 + $i, Flow::ROLE_MEMBER]);
        }
        $pdo->commit();
        // Nobody of them fits: they all dealt with this route before.
        $id = (int) $route['id'];
        $step = $this->stepOf($route, 1);
        $pdo->exec("INSERT INTO document_route_events (tenant_id, route_id, step_id, actor_profile_id, action, occurred_at)
            SELECT 1, {$id}, {$step}, id, 'acknowledged', '2026-01-01 10:00:00' FROM profiles WHERE id >= 10000");
        $pdo->exec("INSERT INTO document_route_recipients (tenant_id, route_id, step_id, profile_id, created_by_event_id, closed_by_event_id, role, created_at)
            SELECT 1, {$id}, {$step}, actor_profile_id, id, id, 'step', '2026-01-01 10:00:00' FROM document_route_events WHERE actor_profile_id >= 10000");

        $all = $this->get($route, 'move-to', Flow::COORDINATOR)['data'];
        self::assertSame([[], true], [$all['people'], $all['more']], 'the first ones by name are looked at, no more');

        $_GET['q'] = 'mEmber z';
        try {
            $found = $this->get($route, 'move-to', Flow::COORDINATOR)['data'];
        } finally {
            unset($_GET['q']);
        }
        self::assertSame([[['id' => Flow::MEMBER, 'name' => 'Member Zaid']], false], [$found['people'], $found['more']], 'a name finds anybody');
    }

    public function testAgainWhenTheNewOnesCanNoLongerAnswerEither(): void
    {
        [, $route] = $this->flow->send();
        $this->leaveCoordinatorsTo(Flow::MEMBER);
        $this->access('suspended', Flow::MEMBER);
        $this->role(Flow::HEAD, Flow::ROLE_COORDINATOR);
        self::assertSame(1, $this->check()['handed_on']);
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        self::assertCount(2, $this->entries($route, RouteAction::HANDED_ON));
    }

    public function testNeverTheSenderAndNeverAnotherWorkspace(): void
    {
        [, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::APPLICANT, Flow::ROLE_COORDINATOR);
        $this->flow->pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_COORDINATOR . ' WHERE profile_id = ' . Flow::STRANGER);
        $result = $this->check();
        self::assertSame(0, $result['handed_on']);
        self::assertGreaterThan(0, $result['told']);
        self::assertSame([], $this->entries($route, RouteAction::HANDED_ON));
        self::assertFalse($this->flow->holds($route, Flow::APPLICANT));
        self::assertFalse($this->flow->holds($route, Flow::STRANGER));
        self::assertStringContainsString('within the hour', $this->told()[0]);

        // Told already, and still looked at every hour.
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        self::assertSame(['told' => 0, 'handed_on' => 1], $this->check());
        self::assertFalse($this->flow->holds($route, Flow::APPLICANT));
    }

    /** What the step itself leaves out counts for the new people too, chosen or not. */
    public function testWhoeverTheStepLeavesOutIsNotAsked(): void
    {
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'lead', 'profile_ref', ['en' => 'Lead'], null, false, [], [], null, null, null);
        [$id, $route] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE document_route_steps SET exclude_named_in = '[\"lead\"]' WHERE position = 1 AND route_id = " . (int) $route['id']);
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"subject\":\"Orbit study\",\"lead\":" . Flow::MEMBER . "}' WHERE tenant_id = 1 AND id = {$id}");
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        self::assertSame(0, $this->check()['handed_on']);
        $this->assertRefused('can’t go to them', fn () => $this->flow->router->moveTo(Flow::TENANT, Flow::HEAD, $route, $this->stepOf($route, 1), Flow::MEMBER, 'Away'));
    }

    /** Taken back, the step's rule still starts from whoever first sent it there. */
    public function testAfterItWasTakenBack(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);
        $this->leaveCoordinatorsTo(Flow::MEMBER);
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null);
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
    }

    /** Whoever sent it on may still take it back: nobody has worked on it. */
    public function testTheOneWhoSentItOnCanStillTakeItBack(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->access('suspended', Flow::HEAD);
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        self::assertTrue($this->flow->recipients->whereabouts()->takeBack(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'])['can'] ?? false);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testNothingHappensToWhatWasTakenBackOrWaitsForItsSender(): void
    {
        [$id, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        $this->flow->pdo->exec("UPDATE form_submissions SET withdrawn_at = '2026-01-01 10:00:00' WHERE id = {$id}");
        self::assertSame(['told' => 0, 'handed_on' => 0], $this->check());
        $this->assertRefused('withdrawn', fn () => $this->flow->router->askAgain(Flow::TENANT, $route, $this->stepOf($route, 1), $this->cohortOf($route)));
    }

    public function testAStepThatNamesOnePersonStaysTheirsUntilAnAdministratorMovesIt(): void
    {
        [, $route] = $this->named();
        $this->access('suspended', Flow::HEAD);
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        $result = $this->check();
        self::assertSame(0, $result['handed_on']);
        self::assertGreaterThan(0, $result['told']);
        self::assertStringContainsString('Open it and choose “Move it to somebody”.', $this->told()[0]);
        self::assertTrue($this->flow->holds($route, Flow::HEAD));

        $step = $this->stepOf($route, 2);
        $where = $this->get($route, 'where', Flow::COORDINATOR)['data']['stuck'];
        self::assertSame(['step_id' => $step, 'stage' => 'Head', 'sent_back' => false, 'can_move' => true, 'can_take_back' => false, 'can_end' => false], $where);
        $people = array_column($this->get($route, 'move-to', Flow::COORDINATOR)['data']['people'], 'id');
        self::assertContains(Flow::MEMBER, $people);
        foreach ([Flow::APPLICANT, Flow::HEAD, Flow::STRANGER] as $never) {
            self::assertNotContains($never, $people);
        }
        self::assertSame([['id' => Flow::MEMBER, 'name' => 'Member Zaid']], $this->get($route, 'move-to?q=zAi', Flow::COORDINATOR)['data']['people']);

        self::assertSame(422, $this->move($route, Flow::MEMBER, ' ')->getStatusCode());
        self::assertSame(422, $this->move($route, Flow::APPLICANT, 'I do it', null, Flow::APPLICANT)->getStatusCode(), 'Not to themselves when they sent it.');
        foreach ([Flow::APPLICANT, Flow::HEAD, Flow::STRANGER, 999] as $never) {
            self::assertSame(422, $this->move($route, $never, 'On leave')->getStatusCode());
        }
        // Nor to somebody who dealt with an earlier step, also when they move it themselves: one person would decide alone.
        self::assertNotContains(Flow::COORDINATOR, $people);
        self::assertSame(422, $this->move($route, Flow::COORDINATOR, 'I do it')->getStatusCode());
        self::assertSame(422, $this->move($route, Flow::COORDINATOR, 'Rana does it', null, Flow::HEAD)->getStatusCode());
        $this->flow->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = " . Flow::REVIEWER);
        self::assertSame(422, $this->move($route, Flow::REVIEWER, 'On leave')->getStatusCode());
        self::assertSame([], $this->entries($route, RouteAction::HANDED_ON));

        self::assertSame(200, $this->move($route, Flow::MEMBER, 'Lina is on leave')->getStatusCode());
        $entry = $this->entries($route, RouteAction::HANDED_ON)[0];
        self::assertSame([Flow::COORDINATOR, 'Lina is on leave', [Flow::MEMBER]], [$entry['actor_profile_id'], $entry['note'], $entry['asked']]);
        self::assertNull($this->get($route, 'where', Flow::COORDINATOR)['data']['stuck']);
        self::assertSame(422, $this->move($route, Flow::REVIEWER_TWO, 'Again')->getStatusCode(), 'Somebody can answer now.');
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
    }

    public function testOnlyAnAdministratorSignedInMovesIt(): void
    {
        [, $route] = $this->named();
        $this->access('suspended', Flow::HEAD);
        $nobody = $this->flow->routesApi(false);
        self::assertSame(403, $this->move($route, Flow::MEMBER, 'On leave', $nobody)->getStatusCode());
        self::assertFalse($this->get($route, 'where', Flow::COORDINATOR, $nobody)['data']['stuck']['can_move']);
        self::assertSame(404, $this->move($route, Flow::MEMBER, 'On leave', $nobody, Flow::REVIEWER)->getStatusCode());

        foreach ([['type' => 'api_key'], ['type' => 'mcp'], ['principal_kind' => McpPrincipal::KIND_AGENT]] as $claim) {
            $request = Flow::request('POST', '/api/routes/1/move-to', Flow::COORDINATOR, ['step_id' => $this->stepOf($route, 2), 'profile_id' => Flow::MEMBER, 'reason' => 'On leave']);
            $request->user = (object) ($claim + ['profile_id' => Flow::COORDINATOR]);
            self::assertSame(403, $this->flow->routesApi(true)->moveTo($request, ['routeId' => (string) $route['id']])->getStatusCode());
        }
        self::assertSame([], $this->entries($route, RouteAction::HANDED_ON));

        // An owner may, whatever their role lets them do.
        $this->flow->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . Flow::COORDINATOR . ')');
        self::assertSame(200, $this->move($route, Flow::MEMBER, 'On leave', $nobody)->getStatusCode());
    }

    /** The new person returning it sends it to whoever sent it there. */
    public function testReturningItStillWorks(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->pdo->exec('UPDATE document_route_steps SET decision = FALSE, decision_quorum = NULL WHERE position = 2');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->access('suspended', Flow::HEAD);
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::RETURNED, null);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
    }

    public function testADocumentGoesOnTooAndItsSenderCanTakeItBack(): void
    {
        $issue = function (int $id): array {
            $this->flow->pdo->exec("INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at) VALUES ({$id}, 1, 'Contract', 'Contract', " . Flow::APPLICANT . ", '2026-01-01 10:00:00')");

            return $this->flow->router->issue(Flow::TENANT, Flow::APPLICANT, ['id' => $id], 'Contract', [
                ['rule_kind' => 'role', 'rule_config' => ['role_id' => Flow::ROLE_HEAD], 'label' => 'Head', 'decision' => true],
            ])['route'];
        };
        $route = $issue(700);
        $this->access('suspended', Flow::HEAD);
        self::assertTrue($this->flow->router->mayTakeBackStuck(Flow::TENANT, Flow::APPLICANT, $route));
        self::assertFalse($this->flow->router->mayTakeBackStuck(Flow::TENANT, Flow::MEMBER, $route));
        $this->assertRefused('Only the person', fn () => $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::TAKEN_BACK, null));
        $this->flow->router->act(Flow::TENANT, Flow::APPLICANT, $route, RouteAction::TAKEN_BACK, 'Sending it to somebody else');
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL'));
        $now = $this->flow->recipients->whereabouts()->now(Flow::TENANT, [(int) $route['id']])[(int) $route['id']];
        self::assertSame('withdrawn', $now['state']);
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM documents WHERE id = 700 AND withdrawn_at IS NULL'), 'The document stands.');

        // Sent again; this time somebody holds the role before they give up.
        $this->access('active', Flow::HEAD);
        $again = $issue(701);
        self::assertFalse($this->flow->router->mayTakeBackStuck(Flow::TENANT, Flow::APPLICANT, $again));
        $this->access('suspended', Flow::HEAD);
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        self::assertSame(1, $this->check()['handed_on']);
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $again, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame(RouteVerdict::APPROVED, $this->flow->events->latestVerdictOnRoute((int) $again['id'], Flow::TENANT));
    }

    /**
     * Two connections: two checks at once, or access given back in the same
     * moment, end in one result. SQLite has one writer, so there the order alone
     * is covered by the tests above.
     */
    public function testTwoAtOnceLeaveOneResult(): void
    {
        $a = $this->flow->pdo;
        if ($a->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $b = $this->secondConnection($a);
        $other = $this->flow->routerOn($b);
        $ask = fn ($router, array $route): array => $router->askAgain(Flow::TENANT, $route, $this->stepOf($route, 1), $this->cohortOf($route));
        $openFor = fn (array $route, int $who): int => $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL AND profile_id = ' . $who . ' AND route_id = ' . (int) $route['id']);

        // Two hourly checks: the second waits, then finds somebody there.
        [, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        $a->beginTransaction();
        self::assertSame([Flow::MEMBER], $ask($this->flow->router, $route));
        $this->waits($b, static fn () => $ask($other, $route));
        $a->commit();
        self::assertSame([], $ask($other, $route));
        self::assertSame(1, $openFor($route, Flow::MEMBER));
        self::assertCount(1, $this->entries($route, RouteAction::HANDED_ON));

        // An administrator and the check at once.
        [, $route] = $this->sentAndStuck();
        $a->beginTransaction();
        self::assertSame([Flow::MEMBER], $ask($this->flow->router, $route));
        $this->waits($b, fn () => $other->moveTo(Flow::TENANT, Flow::HEAD, $route, $this->stepOf($route, 1), Flow::REVIEWER, 'Away'));
        $a->commit();
        $this->assertRefused('Somebody can answer', fn () => $other->moveTo(Flow::TENANT, Flow::HEAD, $route, $this->stepOf($route, 1), Flow::REVIEWER, 'Away'));
        self::assertSame(0, $openFor($route, Flow::REVIEWER));

        // Access given back, not yet saved when the check runs: both have it, and the first one settles it for both.
        [, $route] = $this->sentAndStuck();
        $b->beginTransaction();
        $b->exec("UPDATE memberships SET status = 'active' WHERE tenant_id = 1 AND profile_id = " . Flow::COORDINATOR);
        self::assertSame([Flow::MEMBER], $ask($this->flow->router, $route));
        $b->commit();
        $a->beginTransaction();
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null);
        $this->waits($b, static fn () => $other->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null));
        $a->commit();
        $this->assertRefused('Member Zaid', static fn () => $other->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null));
        self::assertSame(1, $openFor($route, Flow::HEAD));

        // Given back and answered while the check waits: the check has nothing left to do.
        [, $route] = $this->sentAndStuck();
        $cohort = $this->cohortOf($route);
        $step = $this->stepOf($route, 1);
        $this->access('active', Flow::COORDINATOR);
        $a->beginTransaction();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->waits($b, static fn () => $other->askAgain(Flow::TENANT, $route, $step, $cohort));
        $a->commit();
        self::assertSame([], $other->askAgain(Flow::TENANT, $route, $step, $cohort));
        self::assertSame(0, $openFor($route, Flow::MEMBER));

        // The sender takes a stuck document back while the check runs.
        $a->exec("INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at) VALUES (700, 1, 'Contract', 'Contract', " . Flow::APPLICANT . ", '2026-01-01 10:00:00')");
        $this->access('active', Flow::HEAD);
        $route = $this->flow->router->issue(Flow::TENANT, Flow::APPLICANT, ['id' => 700], 'Contract', [
            ['rule_kind' => 'role', 'rule_config' => ['role_id' => Flow::ROLE_HEAD], 'label' => 'Head', 'decision' => true],
        ])['route'];
        $this->access('suspended', Flow::HEAD);
        $this->role(Flow::MEMBER, Flow::ROLE_HEAD);
        $a->beginTransaction();
        self::assertSame([Flow::MEMBER], $ask($this->flow->router, $route));
        $this->waits($b, static fn () => $other->act(Flow::TENANT, Flow::APPLICANT, $route, RouteAction::TAKEN_BACK, null));
        $a->commit();
        $this->assertRefused('', static fn () => $other->act(Flow::TENANT, Flow::APPLICANT, $route, RouteAction::TAKEN_BACK, null));
        self::assertSame(1, $openFor($route, Flow::MEMBER));
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sentAndStuck(): array
    {
        $this->role(Flow::MEMBER, Flow::ROLE_MEMBER);
        $this->access('active', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $sent = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);

        return $sent;
    }

    /** The job as the worker registers it: one notice for each new person, in the wording of any waiting item. */
    public function testTheWorkersOwnJobHandsItOnAndTellsThemOnce(): void
    {
        [, $route] = $this->flow->send();
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->flow->pdo, new TransportRegistry());
        $job = $registry->get(WaitingForNobodyJob::NAME);
        self::assertNotNull($job);
        self::assertSame(['told' => 0, 'handed_on' => 1], $job->handle([]));
        self::assertSame(['told' => 0, 'handed_on' => 0], $job->handle([]));
        self::assertTrue($this->flow->holds($route, Flow::MEMBER));
        self::assertSame([RoutingNotifications::TYPE_AWAITING], array_column(array_filter($this->flow->notices(), static fn (array $n): bool => $n['to'] === Flow::MEMBER), 'type'));
    }

    public function testNoneIsLeftOutHoweverManyWait(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->flow->send();
        }
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role(Flow::MEMBER, Flow::ROLE_COORDINATOR);
        self::assertSame(5, $this->check(2)['handed_on']);
        self::assertSame(5, $this->flow->count('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL AND profile_id = ' . Flow::MEMBER));
    }

    /**
     * Sent to the coordinators, passed on to a head who is named.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function named(): array
    {
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET rule_kind = 'explicit', rule_config = '{\"profile_ids\": [" . Flow::HEAD . "]}' WHERE position = 2");
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        return [$id, $route];
    }

    private function leaveCoordinatorsTo(int $profileId): void
    {
        $this->access('suspended', Flow::COORDINATOR, Flow::COORDINATOR_TWO);
        $this->role($profileId, Flow::ROLE_COORDINATOR);
        self::assertSame(1, $this->check()['handed_on']);
    }

    private function access(string $status, int ...$people): void
    {
        $this->flow->pdo->exec("UPDATE memberships SET status = '{$status}' WHERE tenant_id = 1 AND profile_id IN (" . implode(',', $people) . ')');
    }

    private function role(int $profileId, int $roleId): void
    {
        $this->flow->pdo->exec("UPDATE memberships SET role_id = {$roleId} WHERE tenant_id = 1 AND profile_id = {$profileId}");
    }

    /** @return array<string, mixed> */
    private function check(int $page = 500): array
    {
        return (new WaitingForNobodyJob(
            $this->flow->pdo,
            new NobodyAtStepNotice($this->flow->pdo, $this->flow->dispatcher(), new WorkspaceRecipients($this->flow->pdo, Flow::roles(true))),
            new DatabaseSharedStore($this->flow->pdo),
            $page,
            fn () => $this->flow->router,
            $this->flow->routes,
        ))->handle([]);
    }

    /** @return list<string> */
    private function told(): array
    {
        $stmt = $this->flow->pdo->prepare('SELECT body FROM notifications WHERE type = :type ORDER BY id');
        $stmt->execute([':type' => NobodyAtStepNotice::TYPE]);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param array<string, mixed> $route
     * @return list<array<string, mixed>>
     */
    private function entries(array $route, string $action): array
    {
        return array_values(array_filter(
            $this->flow->events->listForRoute((int) $route['id'], Flow::TENANT),
            static fn (array $event): bool => $event['action'] === $action,
        ));
    }

    /** @param array<string, mixed> $route */
    private function stepOf(array $route, int $position): int
    {
        return $this->flow->count('SELECT id FROM document_route_steps WHERE route_id = ' . (int) $route['id'] . " AND position = {$position}");
    }

    /** @param array<string, mixed> $route */
    private function cohortOf(array $route): int
    {
        return $this->flow->count('SELECT MAX(created_by_event_id) FROM document_route_recipients WHERE route_id = ' . (int) $route['id']);
    }

    private function state(int $submissionId): string
    {
        return (string) ($this->flow->submissions->find(Flow::TENANT, $submissionId)['state'] ?? '');
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function get(array $route, string $what, int $by, ?RoutesApiHandler $api = null): array
    {
        $api ??= $this->flow->routesApi(true);
        $request = new Request('GET', '/api/routes/' . $route['id'] . '/' . $what, [], '');
        $request->user = (object) ['profile_id' => $by];
        $params = ['routeId' => (string) $route['id']];
        $answer = $what === 'where' ? $api->where($request, $params) : $api->moveChoices($request, $params);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());

        return Flow::body($answer);
    }

    /** @param array<string, mixed> $route */
    private function move(array $route, int $to, string $reason, ?RoutesApiHandler $api = null, int $by = Flow::COORDINATOR): Response
    {
        return ($api ?? $this->flow->routesApi(true))->moveTo(
            Flow::request('POST', '/api/routes/' . $route['id'] . '/move-to', $by, ['step_id' => $this->stepOf($route, 2), 'profile_id' => $to, 'reason' => $reason]),
            ['routeId' => (string) $route['id']],
        );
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
