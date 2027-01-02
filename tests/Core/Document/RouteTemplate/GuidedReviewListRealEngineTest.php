<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Tenant\TenantContext;

/** WHIT-1858: what waits for a person on the easy review pages, and what is next. */
final class GuidedReviewListRealEngineTest extends TestCase
{
    private Flow $flow;
    private int $template;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'project_title', 'text', ['en' => 'Title'], null, false, [], [], null, null, null);
        $this->turn(true);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testItIsEmptyWhileThePagesAreOff(): void
    {
        $this->turn(false);
        [, $route] = $this->flow->send();

        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertSame([], $this->waiting(Flow::COORDINATOR));
    }

    public function testANewApplicationSaysWhatItIsAboutAndWhoSentIt(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"subject\":\"x\",\"project_title\":\"Orbit study\"}', reference = 'GR-7' WHERE tenant_id = 1 AND id = {$submission}");

        $response = (new GuidedReviewsApiHandler($this->list(), (new \ReflectionClass(GuidedReviewEmail::class))->newInstanceWithoutConstructor(), $this->flow->router, (new \ReflectionClass(GuidedSendBack::class))->newInstanceWithoutConstructor(), (new \ReflectionClass(GuidedDecision::class))->newInstanceWithoutConstructor(), (new \ReflectionClass(RouteCertificates::class))->newInstanceWithoutConstructor()))->mine(Flow::request('GET', '/api/v1/me/reviews', Flow::COORDINATOR));
        self::assertSame(200, $response->getStatusCode());
        $item = Flow::body($response)['data'][0];

        self::assertSame((int) $route['id'], $item['route_id']);
        self::assertSame($submission, $item['subject_id']);
        self::assertSame('Orbit study', $item['headline']);
        self::assertSame(['en' => 'Grant request'], $item['form']);
        self::assertSame('GR-7', $item['reference']);
        self::assertSame('Applicant Huda', $item['applicant']);
        self::assertSame('new', $item['state']);
        self::assertNull($item['on_behalf_of']);
        // The other coordinator has it too; people it never reached, and the applicant, don't.
        self::assertCount(1, $this->waiting(Flow::COORDINATOR_TWO));
        foreach ([Flow::APPLICANT, Flow::HEAD, Flow::MEMBER, Flow::REVIEWER] as $other) {
            self::assertSame([], $this->waiting($other));
        }
    }

    public function testWhatIsNextFollowsWhatHappened(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER, Flow::REVIEWER_TWO], null, null);
        self::assertSame(['asked', ['undecided' => 0, 'waiting' => 2]], $this->next(Flow::COORDINATOR));

        $opinion = $this->flow->opinionRows->listForRoute($id, Flow::TENANT)[0];
        $this->flow->opinions->answer(Flow::TENANT, $opinion['reviewer_profile_id'], $opinion['id'], 'Shorten it.');
        // WHIT-2355: one is still to answer, so it isn't the coordinator's yet, until that one is late.
        self::assertSame(['asked', ['undecided' => 1, 'waiting' => 1]], $this->next(Flow::COORDINATOR));
        $with = $this->first(Flow::COORDINATOR)['with_reviewers'];
        self::assertSame([1, 1, '2026-12-28 09:00:00'], [count($with['people']), $with['answered'], $with['due_at']]);
        $then = $this->flow->now;
        $this->flow->now = new \DateTimeImmutable('2026-12-28 09:00:00', new \DateTimeZone('UTC'));
        self::assertSame(['opinions', ['undecided' => 1, 'waiting' => 1]], $this->next(Flow::COORDINATOR));
        $this->flow->now = $then;

        $this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR, $opinion['id'], 'kept', null);
        self::assertSame(['asked', ['undecided' => 0, 'waiting' => 1]], $this->next(Flow::COORDINATOR));
        $this->flow->now = new \DateTimeImmutable('2026-12-28 09:00:00', new \DateTimeZone('UTC'));
        self::assertSame(['late', ['undecided' => 0, 'waiting' => 1]], $this->next(Flow::COORDINATOR));
        $this->flow->now = $then;

        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        self::assertSame([], $this->waiting(Flow::COORDINATOR));
        self::assertSame([], $this->waiting(Flow::COORDINATOR_TWO));
        self::assertSame('decide', $this->first(Flow::HEAD)['state']);

        $this->act(Flow::HEAD, $submission, RouteAction::RETURNED, 'Ask about the budget.');
        $back = $this->first(Flow::COORDINATOR);
        self::assertSame('returned', $back['state']);
        self::assertSame('Head Lina', $back['from']);

        $this->act(Flow::COORDINATOR, $submission, RouteAction::SENT_BACK, 'Change the budget.');
        self::assertSame([], $this->waiting(Flow::COORDINATOR));
        $this->flow->resubmit($submission);
        self::assertSame('changed', $this->first(Flow::COORDINATOR)['state']);
    }

    public function testWhatCameBackIsBeforeWhatIsNewAndTheLongestWaitingFirst(): void
    {
        $sent = [];
        foreach (['new later', 'new', 'changed', 'opinions', 'returned later', 'returned'] as $name) {
            [$sent[$name], $route] = $this->flow->send();
            if (str_starts_with($name, 'returned')) {
                $this->act(Flow::COORDINATOR, $sent[$name], RouteAction::FORWARDED);
                $this->act(Flow::HEAD, $sent[$name], RouteAction::RETURNED, 'Why?');
            } elseif ($name === 'changed') {
                $this->act(Flow::COORDINATOR, $sent[$name], RouteAction::SENT_BACK, 'Change it.');
                $this->flow->resubmit($sent[$name]);
            } elseif ($name === 'opinions') {
                $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
                $this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT)[0]['id'], 'Shorten it.');
            }
        }
        // Since when each waits here, whatever was sent first.
        $since = ['returned' => 5, 'returned later' => 2, 'changed' => 9, 'opinions' => 9, 'new' => 20, 'new later' => 10];
        foreach ($since as $name => $days) {
            $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '" . gmdate('Y-m-d H:i:s', time() - $days * 86400) . "' WHERE closed_by_event_id IS NULL AND route_id = " . (int) $this->flow->routeOf($sent[$name])['id']);
        }

        $names = array_flip($sent);
        self::assertSame(
            ['returned', 'returned later', 'changed', 'opinions', 'new', 'new later'],
            array_map(static fn (array $item): string => $names[$item['subject_id']], $this->waiting(Flow::COORDINATOR)),
        );
    }

    public function testADecidedOrWithdrawnApplicationWaitsForNobody(): void
    {
        [$submission] = $this->flow->send();
        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        $this->act(Flow::HEAD, $submission, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame([], $this->waiting(Flow::HEAD));

        [$other] = $this->flow->send(Flow::MEMBER);
        $this->flow->pdo->exec("UPDATE form_submissions SET withdrawn_at = CURRENT_TIMESTAMP WHERE tenant_id = 1 AND id = {$other}");
        self::assertSame([], $this->waiting(Flow::COORDINATOR));
    }

    public function testSomebodyCoveringSeesForWhomAndOnlyOnce(): void
    {
        $this->flow->send();
        $away = $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        );
        foreach ([Flow::MEMBER, Flow::COORDINATOR_TWO] as $delegate) {
            $away->execute([$delegate === Flow::MEMBER ? Flow::COORDINATOR : Flow::HEAD, $delegate, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        }

        $covering = $this->waiting(Flow::MEMBER);
        self::assertCount(1, $covering);
        self::assertSame(['profile_id' => Flow::COORDINATOR, 'name' => 'Coordinator Rana'], $covering[0]['on_behalf_of']);

        // Holds it, and covers for the head, who gets it next: their own item only.
        self::assertNull($this->first(Flow::COORDINATOR_TWO)['on_behalf_of']);
    }

    public function testAnotherWorkspaceSeesNothing(): void
    {
        $this->flow->send();

        self::assertSame([], $this->list()->forPerson(Flow::OTHER, Flow::COORDINATOR));
        self::assertSame([], $this->list()->forPerson(Flow::OTHER, Flow::STRANGER));
        self::assertSame([], $this->waiting(Flow::STRANGER));
    }

    public function testThePageSaysWhoseItemIsOpen(): void
    {
        [$submission, $route] = $this->flow->send();
        $read = fn (int $by): array => Flow::body($this->flow->routesApi()->bySubject(
            Flow::request('GET', '/api/v1/routes?subject_type=form_submission&subject_id=' . $submission, $by)
        ))['data'];

        $data = $read(Flow::COORDINATOR);
        $steps = $this->flow->steps->listForRoute((int) $route['id'], Flow::TENANT);
        self::assertSame(['step_id' => $steps[0]['id'], 'on_behalf_of' => null], $data['routes'][0]['my_item']);
        self::assertSame(Flow::APPLICANT, $data['subject']['author_profile_id']);
        self::assertSame('Applicant Huda', $data['people'][(string) Flow::APPLICANT]);

        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        self::assertNull($read(Flow::COORDINATOR)['routes'][0]['my_item']);

        $this->turn(false);
        self::assertNull($read(Flow::HEAD)['routes'][0]['my_item']);
    }

    public function testAnAnswerThatNamesSomebodyComesWithTheirNameAndNeverFromAnotherWorkspace(): void
    {
        $fields = [
            ['field_key' => 'lead', 'field_type' => 'profile_ref', 'validation' => null],
            ['field_key' => 'team', 'field_type' => 'repeating', 'validation' => ['columns' => [['key' => 'who', 'type' => 'profile_ref']]]],
            ['field_key' => 'name', 'field_type' => 'text', 'validation' => null],
        ];
        $named = $this->flow->submissions->answerNames(Flow::TENANT, $fields, [
            'lead' => (string) Flow::HEAD, 'team' => [['who' => (string) Flow::MEMBER], ['who' => ''], ['who' => (string) Flow::STRANGER]], 'name' => (string) Flow::REVIEWER,
        ]);

        self::assertSame([(string) Flow::HEAD, (string) Flow::MEMBER], array_column($named['profile_ref'], 'value'));
        self::assertSame('Head Lina', $named['profile_ref'][0]['label']);
        self::assertSame([], $named['ou_ref']);
        self::assertSame(['profile_ref' => [], 'ou_ref' => []], $this->flow->submissions->answerNames(Flow::TENANT, $fields, null));
    }

    /** @return array{0: string, 1: array{undecided: int, waiting: int}} */
    private function next(int $by): array
    {
        $item = $this->first($by);

        return [$item['state'], $item['opinions']];
    }

    /** @return array<string, mixed> */
    private function first(int $by): array
    {
        $waiting = $this->waiting($by);
        self::assertNotEmpty($waiting);

        return $waiting[0];
    }

    /** @return list<array<string, mixed>> */
    private function waiting(int $by): array
    {
        return $this->list()->forPerson(Flow::TENANT, $by);
    }

    private function list(): GuidedReviewList
    {
        $f = $this->flow;

        return new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields, now: static fn (): string => $f->now->format('Y-m-d H:i:s'));
    }

    private function act(int $by, int $submission, string $action, ?string $note = null, ?string $verdict = null): void
    {
        $this->flow->router->act(Flow::TENANT, $by, $this->flow->routeOf($submission), $action, $note, $verdict);
    }

    private function turn(bool $on): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $on);
    }
}
