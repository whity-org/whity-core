<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\DocumentRoutingInboxSource;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\ReviewNotes;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * A step that leaves out the people a submission names also leaves them out
 * when they stand in for somebody who is away: Member Zaid is on the project,
 * and the person who has the item named him to decide for them.
 */
final class RouteAwayExclusionRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAStandInTheStepLeavesOutDecidesNothing(): void
    {
        $this->design(
            ['inputs' => [['key' => 'supervisor', 'label' => 'Supervisor', 'label_ar' => null, 'type' => 'person', 'required' => false]]],
            ['exclude_named_in' => ['supervisor']],
        );
        $this->standsIn(Flow::HEAD);
        [$submission, $route] = $this->sentOn(Flow::MEMBER);

        self::assertSame(404, $this->approve($route, Flow::MEMBER), 'the supervisor must not decide their own project');
        self::assertTrue($this->flow->holds($route, Flow::HEAD), 'it still waits for the head');
        try {
            $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, 'approved');
            self::fail('the engine itself refuses it too');
        } catch (RoutingRejectedException) {
        }
        self::assertNull($this->flow->router->returnsTo(Flow::TENANT, Flow::MEMBER, $route));
        self::assertFalse($this->reaches($submission, $route));
        self::assertSame([0, 0], $this->waiting());

        // On a project he is not on, he decides for the head as before.
        [$other, $second] = $this->sentOn(Flow::REVIEWER);
        self::assertTrue($this->reaches($other, $second));
        self::assertSame([1, 1], $this->waiting());
        self::assertSame(201, $this->approve($second, Flow::MEMBER));
        self::assertFalse($this->flow->holds($second, Flow::HEAD));
    }

    public function testAStandInTheStepLeavesOutNeitherReviewsNorAsksForOpinions(): void
    {
        $this->design(['exclude_named_in' => ['lead']], []);
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'lead', 'profile_ref', ['en' => 'Lead'], null, false, [], [], null, null, null);
        $this->standsIn(Flow::COORDINATOR);
        $notes = new ReviewNotes($this->flow->pdo, new GuidedReview($this->flow->templates), $this->flow->routes, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients);

        [$submission, $route] = $this->flow->send();
        self::assertNotNull($this->flow->opinions->askable(Flow::TENANT, Flow::MEMBER, (int) $route['id']), 'precondition: he covers the coordinator');
        self::assertCount(1, $this->reviews());
        self::assertNotNull($notes->mine(Flow::TENANT, Flow::MEMBER, (int) $route['id']));

        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"subject\":\"Orbit study\",\"lead\":" . Flow::MEMBER . "}' WHERE tenant_id = 1 AND id = {$submission}");
        self::assertNull($this->flow->opinions->askable(Flow::TENANT, Flow::MEMBER, (int) $route['id']));
        self::assertSame([], $this->reviews());
        self::assertSame([0, 0], $this->waiting());
        self::assertNull($notes->mine(Flow::TENANT, Flow::MEMBER, (int) $route['id']));
        self::assertNull($this->flow->router->previewForward(Flow::TENANT, Flow::MEMBER, $route));
        self::assertFalse($this->reaches($submission, $route));
        self::assertNotNull($this->flow->opinions->askable(Flow::TENANT, Flow::COORDINATOR, (int) $route['id']), 'the coordinator still has it');
    }

    /** WHIT-2104: "away from Sunday" starts and ends at midnight where the workspace is, for the list and for who is told. */
    public function testAwayStartsAndEndsWithTheWorkspacesOwnDay(): void
    {
        [, $route] = $this->flow->send();
        $step = (int) ($this->flow->recipients->findOpenForProfile(Flow::TENANT, (int) $route['id'], Flow::COORDINATOR)['step_id'] ?? 0);
        $away = new AwayService($this->flow->pdo);
        // At any hour, one of these two is on another day than UTC.
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
            $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::TIMEZONE, $zone);
            $day = static fn (string $move): string => (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->modify($move)->format('Y-m-d');
            foreach ([['today', '+2 days', true], ['+1 day', '+3 days', false], ['-3 days', 'today', false], ['-3 days', '+1 day', true]] as [$from, $back, $covered]) {
                $this->flow->pdo->exec('DELETE FROM away_periods');
                $this->flow->pdo->prepare(
                    "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
                )->execute([Flow::COORDINATOR, Flow::MEMBER, $day($from), $day($back)]);
                $said = "{$zone}, from {$from}, back {$back}";
                self::assertSame($covered ? [Flow::COORDINATOR] : [], $this->flow->recipients->coveredBy(Flow::TENANT, Flow::MEMBER), $said);
                self::assertSame($covered ? Flow::MEMBER : null, $this->flow->recipients->standInFor(Flow::TENANT, $step, Flow::COORDINATOR), $said);
                self::assertSame($covered, ($away->listForTenant(Flow::TENANT)[0]['status'] ?? null) === AwayService::IN_FORCE, $said);
            }
        }
    }

    /** WHIT-2104: what somebody decided before they left is on nobody's list, so nobody is told of it. */
    public function testAStandInHearsNothingOfWhatWasDecidedBefore(): void
    {
        [, $route] = $this->flow->send();
        $step = (int) ($this->flow->recipients->findOpenForProfile(Flow::TENANT, (int) $route['id'], Flow::COORDINATOR)['step_id'] ?? 0);
        $this->standsIn(Flow::COORDINATOR);
        self::assertSame(Flow::MEMBER, $this->flow->recipients->standInFor(Flow::TENANT, $step, Flow::COORDINATOR));
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertNull($this->flow->recipients->standInFor(Flow::TENANT, $step, Flow::COORDINATOR));
    }

    /**
     * @param array<string, mixed> $coordinator
     * @param array<string, mixed> $head
     */
    private function design(array $coordinator, array $head): void
    {
        $id = $this->flow->template($coordinator, 'Leaves people out', $head);
        $this->flow->templates->update($id, Flow::TENANT, 'Leaves people out', null, true, false);
        $this->flow->formId = $this->flow->form($id, 'leaves_out');
    }

    private function standsIn(int $away): void
    {
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT,
            $away,
            Flow::MEMBER,
            gmdate('Y-m-d'),
            gmdate('Y-m-d', time() + 3 * 86400),
            ['flows'],
            null,
        ));
    }

    /** @return array{0: int, 1: array<string, mixed>} sent, and passed on to the head naming a supervisor */
    private function sentOn(int $supervisor): array
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null, values: ['supervisor' => (string) $supervisor]);

        return [$submission, $route];
    }

    /** @param array<string, mixed> $route */
    private function approve(array $route, int $by): int
    {
        return $this->flow->routesApi()->act(
            Flow::request('POST', '/x', $by, ['action' => RouteAction::ACKNOWLEDGED, 'verdict' => 'approved']),
            ['routeId' => (string) $route['id']],
        )->getStatusCode();
    }

    /** @param array<string, mixed> $route */
    private function reaches(int $submission, array $route): bool
    {
        $reads = $this->flow->recipients->hasAnyOnSubject(Flow::TENANT, FormSubmissionRouteSubject::TYPE, $submission, Flow::MEMBER);
        self::assertSame($reads, $this->flow->recipients->hasStepItemOnRoute(Flow::TENANT, (int) $route['id'], Flow::MEMBER));

        return $reads;
    }

    /** @return array{0: int, 1: int} The inbox's count and its list. */
    private function waiting(): array
    {
        $inbox = new DocumentRoutingInboxSource($this->flow->recipients);

        return [
            $inbox->count(Flow::TENANT, Flow::MEMBER, true),
            count($inbox->list(Flow::TENANT, Flow::MEMBER, true, 10, 0)),
        ];
    }

    /** @return list<array<string, mixed>> What waits on the easy review pages. */
    private function reviews(): array
    {
        return (new GuidedReviewList($this->flow->pdo, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients, $this->flow->fields))
            ->forPerson(Flow::TENANT, Flow::MEMBER);
    }
}
