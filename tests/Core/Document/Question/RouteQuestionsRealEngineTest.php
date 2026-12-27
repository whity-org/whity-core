<?php

declare(strict_types=1);

namespace Tests\Core\Document\Question;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\RouteQuestionsApiHandler;
use Whity\Core\Document\Question\RouteQuestions;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Tenant\TenantContext;

/** WHIT-2156: a question to the applicant about one answer, without sending the application back. */
final class RouteQuestionsRealEngineTest extends TestCase
{
    private Flow $flow;
    private int $submission;
    private int $route;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $template = $this->flow->template([], 'Guided');
        $this->flow->pdo->exec("UPDATE document_route_templates SET guided_review = TRUE WHERE id = {$template}");
        $this->flow->formId = $this->flow->form($template, 'guided_form');
        [$this->submission, $route] = $this->flow->send();
        $this->route = (int) $route['id'];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testBothSidesWriteInOneConversationAndNothingMoves(): void
    {
        self::assertSame(200, $this->ask(Flow::COORDINATOR, 'budget', ' Is this for one year? '));
        $mine = $this->page(Flow::APPLICANT);
        self::assertFalse($mine['can_ask']);
        self::assertNull($mine['applicant']);
        self::assertCount(1, $mine['questions']);
        self::assertSame(['budget', ['en' => 'Budget'], true, false, true], [
            $mine['questions'][0]['field'], $mine['questions'][0]['title'], $mine['questions'][0]['open'],
            $mine['questions'][0]['answered'], $mine['questions'][0]['waits_for_applicant'],
        ]);
        // The applicant reads the words, and not who wrote them.
        self::assertSame(['Is this for one year?', false, null], [$mine['questions'][0]['messages'][0]['text'], $mine['questions'][0]['messages'][0]['mine'], $mine['questions'][0]['messages'][0]['name']]);

        $id = $mine['questions'][0]['id'];
        self::assertSame(200, $this->write(Flow::APPLICANT, $id, 'Yes, one year.'));
        $theirs = $this->page(Flow::COORDINATOR_TWO);
        self::assertTrue($theirs['can_ask']);
        self::assertSame('Applicant Huda', $theirs['applicant']);
        self::assertTrue($theirs['questions'][0]['answered']);
        self::assertSame(['Coordinator Rana', 'Applicant Huda'], array_column($theirs['questions'][0]['messages'], 'name'));

        // Asked again about the same answer: the same conversation.
        self::assertSame(200, $this->ask(Flow::COORDINATOR_TWO, 'budget', 'Thank you.'));
        self::assertCount(1, $this->page(Flow::COORDINATOR)['questions']);
        self::assertSame(3, $this->flow->count('SELECT COUNT(*) FROM route_question_messages'));
        self::assertTrue($this->flow->holds(['id' => $this->route], Flow::COORDINATOR));
        $data = $this->flow->pdo->query("SELECT data FROM form_submissions WHERE id = {$this->submission}");
        self::assertNotFalse($data);
        self::assertSame(100, (int) json_decode((string) $data->fetchColumn(), true)['budget']);
    }

    public function testNobodyElseReadsOrWritesIt(): void
    {
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $this->route, [Flow::REVIEWER], null, null);
        $this->ask(Flow::COORDINATOR, 'budget', 'One year?');
        $id = $this->page(Flow::COORDINATOR)['questions'][0]['id'];

        foreach ([Flow::REVIEWER, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->api()->list(Flow::request('GET', '/x', $other), ['routeId' => (string) $this->route])->getStatusCode());
            self::assertSame(404, $this->ask($other, 'budget', 'x'));
            self::assertSame(404, $this->write($other, $id, 'x'));
            self::assertSame(404, $this->close($other, $id));
        }
        // The applicant answers; they don't open one, or close it.
        self::assertSame(404, $this->ask(Flow::APPLICANT, 'budget', 'x'));
        self::assertSame(404, $this->close(Flow::APPLICANT, $id));
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->api()->list(Flow::request('GET', '/x', Flow::COORDINATOR), ['routeId' => (string) $this->route])->getStatusCode());
        self::assertSame(404, $this->write(Flow::APPLICANT, $id, 'x'));
    }

    public function testTheHeadNeverReadsItEvenOnceTheApplicationIsTheirs(): void
    {
        $this->ask(Flow::COORDINATOR, 'budget', 'One year?');
        $id = $this->page(Flow::COORDINATOR)['questions'][0]['id'];
        $this->act(Flow::COORDINATOR, RouteAction::FORWARDED);

        self::assertSame(404, $this->api()->list(Flow::request('GET', '/x', Flow::HEAD), ['routeId' => (string) $this->route])->getStatusCode());
        // Those it was with can read it, and nobody writes any more.
        foreach ([Flow::COORDINATOR, Flow::APPLICANT] as $reader) {
            $page = $this->page($reader);
            self::assertFalse($page['can_ask']);
            self::assertFalse($page['questions'][0]['open']);
        }
        self::assertSame(422, $this->write(Flow::APPLICANT, $id, 'Too late'));
        self::assertSame(404, $this->ask(Flow::COORDINATOR, 'budget', 'x'));
    }

    public function testAClosedQuestionIsReadOnlyAndANewOneCanBeAsked(): void
    {
        $this->ask(Flow::COORDINATOR, 'budget', 'One year?');
        $id = $this->page(Flow::COORDINATOR)['questions'][0]['id'];
        self::assertSame(200, $this->close(Flow::COORDINATOR_TWO, $id));
        self::assertSame(200, $this->close(Flow::COORDINATOR, $id));
        self::assertSame(422, $this->write(Flow::APPLICANT, $id, 'Yes'));
        $this->ask(Flow::COORDINATOR, 'budget', 'And after it?');
        self::assertSame([false, true], array_column($this->page(Flow::APPLICANT)['questions'], 'open'));
    }

    public function testItSaysWhatIsWrongWithTheWords(): void
    {
        self::assertSame(422, $this->ask(Flow::COORDINATOR, 'budget', '   '));
        self::assertSame(422, $this->ask(Flow::COORDINATOR, 'nothing', 'x'));
        self::assertSame(422, $this->ask(Flow::COORDINATOR, 'budget', str_repeat('x', RouteQuestions::MAX + 1)));
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_questions'));
    }

    public function testItIsOnlyOnTheEasyPages(): void
    {
        $this->flow->pdo->exec('UPDATE document_route_templates SET guided_review = FALSE');
        self::assertSame(404, $this->ask(Flow::COORDINATOR, 'budget', 'x'));
    }

    private function api(): RouteQuestionsApiHandler
    {
        return new RouteQuestionsApiHandler(new RouteQuestions(
            $this->flow->pdo,
            new GuidedReview($this->flow->templates),
            $this->flow->routes,
            $this->flow->steps,
            new RouteEdgeRepository($this->flow->pdo),
            $this->flow->recipients,
            fn (): \DateTimeImmutable => $this->flow->now,
        ));
    }

    /** @return array<string, mixed> */
    private function page(int $who): array
    {
        $response = $this->api()->list(Flow::request('GET', '/x', $who), ['routeId' => (string) $this->route]);
        self::assertSame(200, $response->getStatusCode());

        return Flow::body($response)['data'];
    }

    private function ask(int $who, string $field, string $text): int
    {
        return $this->api()->ask(Flow::request('POST', '/x', $who, ['field' => $field, 'text' => $text]), ['routeId' => (string) $this->route])->getStatusCode();
    }

    private function write(int $who, int $id, string $text): int
    {
        return $this->api()->write(Flow::request('POST', '/x', $who, ['text' => $text]), ['id' => (string) $id])->getStatusCode();
    }

    private function close(int $who, int $id): int
    {
        return $this->api()->close(Flow::request('POST', '/x', $who), ['id' => (string) $id])->getStatusCode();
    }

    private function act(int $who, string $action): void
    {
        $response = $this->flow->routesApi()->act(Flow::request('POST', '/x', $who, ['action' => $action]), ['routeId' => (string) $this->route]);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
    }
}
