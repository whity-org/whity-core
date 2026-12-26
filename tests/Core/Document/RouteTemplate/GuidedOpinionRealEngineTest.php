<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\ReviewNotes;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1864: a reviewer sends an opinion section by section, and the
 * coordinator keeps, edits or removes each note by itself. On SQLite, and on
 * PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class GuidedOpinionRealEngineTest extends TestCase
{
    use TwoConnections;

    private Flow $flow;
    private int $template;
    /** @var array<string, mixed> */
    private array $route;
    private int $opinion;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->flow->pdo->exec("UPDATE form_fields SET section_key = CASE field_key WHEN 'subject' THEN 'about' ELSE 'money' END WHERE form_id = {$this->flow->formId}");
        $this->flow->pdo->prepare('UPDATE forms SET sections = ? WHERE id = ?')->execute(['[{"key":"about","title":{"en":"About it"}},{"key":"money","title":{"en":"Money","ar":"المال"}}]', $this->flow->formId]);
        $this->turn(true);
        [, $this->route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $this->routeId(), [Flow::REVIEWER], null, 'The budget?');
        $this->opinion = (int) $this->view()['opinions'][0]['id'];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAnOpinionByPartsReachesTheCoordinatorPartByPart(): void
    {
        $notes = new ReviewNotes($this->flow->pdo, new GuidedReview($this->flow->templates), $this->flow->routes, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients);
        $this->flow->opinions->whenAnswered($notes->markUsed(...));
        self::assertTrue($notes->write(Flow::TENANT, Flow::REVIEWER, $this->routeId(), 'budget', 'low'));
        self::assertTrue($notes->write(Flow::TENANT, Flow::COORDINATOR, $this->routeId(), 'budget', 'mine'));

        $asked = $this->asReviewer();
        self::assertTrue($asked['guided']);
        self::assertSame(['waiting', null, []], [$asked['status'], $asked['overall'], $asked['parts']]);

        self::assertSame(200, $this->answer(['overall' => 'changes', 'parts' => [['part' => '', 'text' => 'Well written.'], ['part' => 'money', 'text' => ' Too low. '], ['part' => 'about', 'text' => '  ']], 'seen_version' => 1]));
        self::assertSame(['', 'mine'], [implode('', $notes->mine(Flow::TENANT, Flow::REVIEWER, $this->routeId()) ?? []), implode('', $notes->mine(Flow::TENANT, Flow::COORDINATOR, $this->routeId()) ?? [])]);

        $one = $this->view()['opinions'][0];
        self::assertSame('changes', $one['overall']);
        self::assertEquals([
            ['part' => 'money', 'title' => ['ar' => 'المال', 'en' => 'Money'], 'original' => 'Too low.', 'decision' => null, 'text' => 'Too low.'],
            ['part' => '', 'title' => null, 'original' => 'Well written.', 'decision' => null, 'text' => 'Well written.'],
        ], $one['parts']);
        self::assertSame("Money\nToo low.\n\nWell written.", $one['text']);
        self::assertSame([1, ''], [$this->view()['undecided'], $this->view()['note']]);
        self::assertSame(['opinions', 1], $this->next(Flow::COORDINATOR));

        self::assertSame(200, $this->decide(['decision' => 'edited', 'text' => 'Please raise it.', 'part' => 'money', 'seen' => $one['state']]));
        self::assertSame(1, $this->view()['undecided'], 'the other part is still open');
        self::assertSame(['opinions', 1], $this->next(Flow::COORDINATOR));
        self::assertSame(200, $this->decide(['decision' => 'removed', 'part' => '']));
        self::assertSame([0, "Money\nPlease raise it."], [$this->view()['undecided'], $this->view()['note']]);
        self::assertSame(['new', 0], $this->next(Flow::COORDINATOR));

        // The reviewer still reads their own words, and nobody else's choices.
        $mine = $this->asReviewer();
        self::assertSame(['Too low.', 'Well written.'], array_column($mine['parts'], 'text'));
        self::assertStringNotContainsString('raise it', (string) json_encode($mine));
        // The form changed since: what was written still says what it was about.
        $this->flow->pdo->exec("UPDATE forms SET sections = '[]' WHERE id = {$this->flow->formId}");
        self::assertSame('Money', $this->view()['opinions'][0]['parts'][0]['title']['en']);
    }

    public function testGoodAsItIsNeedsNoWordsAndLeavesNothingToDecide(): void
    {
        self::assertSame(422, $this->answer(['overall' => 'changes', 'parts' => []]));
        self::assertSame(422, $this->answer(['overall' => 'against', 'parts' => [['part' => 'money', 'text' => ' ']]]));
        self::assertSame(200, $this->answer(['overall' => 'good']));
        $one = $this->view()['opinions'][0];
        self::assertSame(['answered', 'good', [], null, false], [$one['status'], $one['overall'], $one['parts'], $one['decision'], $one['can_decide']]);
        self::assertSame(0, $this->view()['undecided']);
        self::assertSame(['new', 0], $this->next(Flow::COORDINATOR));
        self::assertSame(422, $this->decide(['decision' => 'kept']));
        // Sent once.
        self::assertSame(422, $this->answer(['overall' => 'against', 'parts' => [['part' => '', 'text' => 'No']]]));
    }

    public function testWhatCantBeAnswered(): void
    {
        foreach ([
            ['overall' => 'fine'], ['overall' => null], ['overall' => 'good', 'parts' => 'x'], ['overall' => 'good', 'parts' => [['part' => 'money']]],
            ['overall' => 'good', 'parts' => [['part' => 'nothing_like_it', 'text' => 'x']]], ['overall' => 'good', 'parts' => [['part' => 'money', 'text' => 'x'], ['part' => 'money', 'text' => 'y']]],
            ['overall' => 'good', 'parts' => [['part' => 'money', 'text' => str_repeat('ا', RouteOpinions::MAX_TEXT + 1)]]], ['overall' => 'good', 'seen_version' => 'x'],
        ] as $body) {
            self::assertSame(422, $this->answer($body), (string) json_encode($body));
        }
        foreach ([Flow::COORDINATOR, Flow::REVIEWER_TWO, Flow::APPLICANT, Flow::HEAD, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->answer(['overall' => 'good'], $other));
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->answer(['overall' => 'good']));
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        self::assertSame('waiting', $this->asReviewer()['status']);
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_opinion_notes'));
    }

    public function testTheApplicationOrTheNoteChangedAfterItWasRead(): void
    {
        $this->flow->pdo->exec("INSERT INTO route_subject_versions (tenant_id, subject_type, subject_id, version, content_hash, data, created_at)
            SELECT tenant_id, subject_type, subject_id, 2, 'other', data, '2026-12-22 10:00:00' FROM route_subject_versions WHERE version = 1 AND subject_id = " . (int) $this->route['subject_id']);
        $words = ['overall' => 'changes', 'parts' => [['part' => 'money', 'text' => 'Too low.']]];
        self::assertSame(409, $this->answer($words + ['seen_version' => 1]));
        self::assertSame('waiting', $this->asReviewer()['status'], 'Nothing was sent.');
        self::assertSame(200, $this->answer($words + ['seen_version' => 2]));

        $seen = $this->view()['opinions'][0]['state'];
        self::assertSame(200, $this->decide(['decision' => 'removed', 'part' => 'money', 'seen' => $seen], Flow::COORDINATOR_TWO));
        self::assertSame(409, $this->decide(['decision' => 'kept', 'part' => 'money', 'seen' => $seen]));
        self::assertSame('removed', $this->view()['opinions'][0]['decision']);
        self::assertSame(200, $this->decide(['decision' => 'kept', 'part' => 'money', 'seen' => $this->view()['opinions'][0]['state']]));
        self::assertSame(422, $this->decide(['decision' => 'kept', 'part' => 'about']));
        foreach ([Flow::REVIEWER, Flow::APPLICANT, Flow::HEAD, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->decide(['decision' => 'kept', 'part' => 'money'], $other));
        }
    }

    public function testAReviewersListSaysByWhenAndNotWhoApplied(): void
    {
        $item = $this->list()->forPerson(Flow::TENANT, Flow::REVIEWER)[0];
        self::assertSame(['give_opinion', '2026-12-28 09:00:00', 'Coordinator Rana', null], [$item['state'], $item['due_at'], $item['from'], $item['applicant']]);
        self::assertSame([], $this->list()->forPerson(Flow::TENANT, Flow::REVIEWER_TWO));
        self::assertSame([], $this->list()->forPerson(Flow::OTHER, Flow::REVIEWER));
        $this->turn(false);
        self::assertSame([], $this->list()->forPerson(Flow::TENANT, Flow::REVIEWER));
        self::assertFalse($this->asReviewer()['guided']);
        $this->turn(true);
        // Passed on without waiting: nothing more is asked of them.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route, RouteAction::FORWARDED, 'Fine.');
        self::assertSame([], $this->list()->forPerson(Flow::TENANT, Flow::REVIEWER));
        self::assertSame(422, $this->answer(['overall' => 'good']));
    }

    public function testAnAnswerAndTakingItBackAtTheSameInstant(): void
    {
        if ($this->flow->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $theirs = $this->secondConnection($this->flow->pdo);
        $rows = new RouteOpinionRepository($theirs);
        $this->flow->pdo->beginTransaction();
        self::assertTrue($this->flow->opinionRows->close(Flow::TENANT, $this->opinion, RouteOpinionRepository::CANCELLED, Flow::COORDINATOR, '2026-12-21 09:00:00'));
        $this->waits($theirs, fn () => $rows->close(Flow::TENANT, $this->opinion, RouteOpinionRepository::ANSWERED, Flow::REVIEWER, '2026-12-21 09:00:00', 1, 'good'));
        $this->flow->pdo->commit();
        try {
            $this->flow->opinions->answerInParts(Flow::TENANT, Flow::REVIEWER, $this->opinion, 'good', [], 1);
            self::fail('Two people ended the same request.');
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString('no longer waiting', $e->clientMessage);
        }
        self::assertSame('cancelled', $this->view()['opinions'][0]['status']);
    }

    private function routeId(): int
    {
        return (int) $this->route['id'];
    }

    private function list(): GuidedReviewList
    {
        return new GuidedReviewList($this->flow->pdo, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients, $this->flow->fields);
    }

    /** @return array{0: string, 1: int} */
    private function next(int $who): array
    {
        $item = $this->list()->forPerson(Flow::TENANT, $who)[0];

        return [$item['state'], $item['opinions']['undecided']];
    }

    /** @return array<string, mixed> */
    private function view(): array
    {
        return $this->flow->opinions->forCoordinator(Flow::TENANT, Flow::COORDINATOR, $this->routeId()) ?? [];
    }

    /** @return array<string, mixed> what the reviewer's own page says about the request */
    private function asReviewer(): array
    {
        $response = $this->flow->routesApi()->bySubject(Flow::request('GET', '/x?subject_type=form_submission&subject_id=' . $this->route['subject_id'], Flow::REVIEWER));

        return Flow::body($response)['data']['my_opinions'][0];
    }

    /** @param array<string, mixed> $body */
    private function answer(array $body, int $who = Flow::REVIEWER): int
    {
        return $this->flow->opinionsApi()->answer(Flow::request('POST', '/x', $who, $body), ['id' => (string) $this->opinion])->getStatusCode();
    }

    /** @param array<string, mixed> $body */
    private function decide(array $body, int $who = Flow::COORDINATOR): int
    {
        return $this->flow->opinionsApi()->note(Flow::request('POST', '/x', $who, $body), ['id' => (string) $this->opinion])->getStatusCode();
    }

    private function turn(bool $on): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $on);
    }
}
