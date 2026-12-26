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
use Whity\Core\Tenant\TenantContext;

/**
 * Whoever decides for somebody who is away does not decide what they sent
 * themselves (WHIT-2139): it waits for the person who is away.
 */
final class RouteStandInOwnRequestRealEngineTest extends TestCase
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

    public function testTheSenderDecidesNothingForWhoeverIsAway(): void
    {
        $this->standsIn(Flow::HEAD);
        [$submission, $route] = $this->atTheHead(Flow::APPLICANT);

        $this->refused($route);
        self::assertTrue($this->flow->holds($route, Flow::HEAD), 'it still waits for the head');
        self::assertSame([0, 0], $this->waiting());
        self::assertFalse($this->flow->recipients->hasAnyOnSubject(Flow::TENANT, FormSubmissionRouteSubject::TYPE, $submission, Flow::APPLICANT));
        self::assertFalse($this->flow->recipients->hasStepItemOnRoute(Flow::TENANT, (int) $route['id'], Flow::APPLICANT));
        self::assertSame($this->flow->recipients->memberName(Flow::TENANT, Flow::HEAD), $this->ownRequestWith($route));

        // The head answers it, and what others send waits for the stand-in as before.
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, 'approved');
        [, $other] = $this->atTheHead(Flow::MEMBER);
        self::assertSame([1, 1], $this->waiting());
        self::assertNull($this->ownRequestWith($other));
        $this->flow->router->act(Flow::TENANT, Flow::APPLICANT, $other, RouteAction::ACKNOWLEDGED, null, 'approved');
        self::assertFalse($this->flow->holds($other, Flow::HEAD));
    }

    public function testNeitherWhoeverSentItOnItsWayNorWhoeverItIsFrom(): void
    {
        $this->standsIn(Flow::HEAD);
        [, $route] = $this->atTheHead(Flow::APPLICANT);
        $this->flow->pdo->exec('UPDATE document_routes SET created_by = ' . Flow::MEMBER . ' WHERE id = ' . (int) $route['id']);
        $this->refused($route);

        [, $started] = $this->atTheHead(Flow::MEMBER);
        $this->flow->pdo->exec('UPDATE document_routes SET created_by = ' . Flow::APPLICANT . ' WHERE id = ' . (int) $started['id']);
        $this->refused($started);
        self::assertSame([0, 0], $this->waiting());
    }

    public function testTheSenderNeitherPassesItOnNorAsksForOpinions(): void
    {
        $this->standsIn(Flow::COORDINATOR);
        [, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $notes = new ReviewNotes($this->flow->pdo, new GuidedReview($this->flow->templates), $this->flow->routes, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients);
        $list = new GuidedReviewList($this->flow->pdo, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients, $this->flow->fields);

        $this->refused($route, RouteAction::FORWARDED);
        self::assertNull($this->flow->router->previewForward(Flow::TENANT, Flow::APPLICANT, $route));
        self::assertNull($this->flow->router->returnsTo(Flow::TENANT, Flow::APPLICANT, $route));
        self::assertNull($this->flow->opinions->askable(Flow::TENANT, Flow::APPLICANT, $id));
        self::assertNull($notes->mine(Flow::TENANT, Flow::APPLICANT, $id));
        self::assertSame([], $list->forPerson(Flow::TENANT, Flow::APPLICANT));
    }

    public function testASenderTheRouteNamesStillAnswersTheirOwnItem(): void
    {
        $this->flow->formId = $this->flow->form(
            $this->flow->template([], 'The sender approves', ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [Flow::APPLICANT, Flow::HEAD]], 'decision_quorum' => 'any']),
            'sender_approves',
        );
        $this->standsIn(Flow::HEAD);
        [, $route] = $this->atTheHead(Flow::APPLICANT);

        self::assertSame([1, 1], $this->waiting());
        $this->flow->router->act(Flow::TENANT, Flow::APPLICANT, $route, RouteAction::ACKNOWLEDGED, null, 'approved');
        self::assertFalse($this->flow->holds($route, Flow::APPLICANT));
    }

    private function standsIn(int $away): void
    {
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT,
            $away,
            Flow::APPLICANT,
            gmdate('Y-m-d'),
            gmdate('Y-m-d', time() + 3 * 86400),
            ['flows'],
            null,
        ));
    }

    /** @return array{0: int, 1: array<string, mixed>} sent by them, and passed on to the head */
    private function atTheHead(int $by): array
    {
        [$submission, $route] = $this->flow->send($by);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        return [$submission, $route];
    }

    /** @param array<string, mixed> $route */
    private function refused(array $route, string $action = RouteAction::ACKNOWLEDGED): void
    {
        try {
            $this->flow->router->act(Flow::TENANT, Flow::APPLICANT, $route, $action, null, $action === RouteAction::ACKNOWLEDGED ? 'approved' : null);
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString('You sent this yourself', $e->getMessage());

            return;
        }
        self::fail('a stand-in must not answer their own request');
    }

    /** @param array<string, mixed> $route */
    private function ownRequestWith(array $route): ?string
    {
        $response = $this->flow->routesApi(readsForms: true)->where(Flow::request('GET', '/x', Flow::APPLICANT), ['routeId' => (string) $route['id']]);
        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['own_request_with'];
    }

    /** @return array{0: int, 1: int} The inbox's count and its list. */
    private function waiting(): array
    {
        $inbox = new DocumentRoutingInboxSource($this->flow->recipients);

        return [
            $inbox->count(Flow::TENANT, Flow::APPLICANT, true),
            count($inbox->list(Flow::TENANT, Flow::APPLICANT, true, 10, 0)),
        ];
    }
}
