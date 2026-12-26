<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\ReviewNotesApiHandler;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\ReviewNotes;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1862: a note beside an answer is its writer's alone.
 * On SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class ReviewNotesRealEngineTest extends TestCase
{
    private Flow $flow;
    private int $template;
    private ReviewNotesApiHandler $api;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->turn(true);
        $notes = new ReviewNotes($this->flow->pdo, new GuidedReview($this->flow->templates), $this->flow->routes, $this->flow->steps, new RouteEdgeRepository($this->flow->pdo), $this->flow->recipients);
        $notes->subscribe($this->flow->hooks);
        $this->api = new ReviewNotesApiHandler($notes);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testItIsWrittenChangedAndTakenAway(): void
    {
        [, $route] = $this->flow->send();
        self::assertSame([], $this->read($route, Flow::COORDINATOR));

        self::assertSame(200, $this->write($route, Flow::COORDINATOR, 'budget', '  What is it for?  '));
        self::assertSame(200, $this->write($route, Flow::COORDINATOR, 'subject', 'Clear.'));
        self::assertSame(['budget' => 'What is it for?', 'subject' => 'Clear.'], $this->read($route, Flow::COORDINATOR));

        $this->write($route, Flow::COORDINATOR, 'budget', 'Who pays?');
        $this->write($route, Flow::COORDINATOR, 'subject', ' ');
        self::assertSame(['budget' => 'Who pays?'], $this->read($route, Flow::COORDINATOR));
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM review_notes'));
    }

    public function testNobodyElseReadsIt(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->write($route, Flow::COORDINATOR, 'budget', 'Mine alone.');

        // They review it too, and each has their own.
        self::assertSame([], $this->read($route, Flow::COORDINATOR_TWO));
        self::assertSame([], $this->read($route, Flow::REVIEWER));
        self::assertSame(200, $this->write($route, Flow::REVIEWER, 'budget', 'The reviewer’s.'));
        self::assertSame(['budget' => 'Mine alone.'], $this->read($route, Flow::COORDINATOR));

        foreach ([Flow::APPLICANT, Flow::REVIEWER_TWO, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertNull($this->read($route, $other));
            self::assertSame(404, $this->write($route, $other, 'budget', 'x'));
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        foreach ([Flow::COORDINATOR, Flow::STRANGER] as $other) {
            self::assertNull($this->read($route, $other));
            self::assertSame(404, $this->write($route, $other, 'budget', 'x'));
        }

        // Nothing the other people read has it, nor the page everybody's trail is on.
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $page = $this->flow->routesApi()->bySubject(Flow::request('GET', "/x?subject_type=form_submission&subject_id={$route['subject_id']}", Flow::COORDINATOR_TWO))->getBody();
        self::assertStringNotContainsString('Mine alone.', $page);
        self::assertStringNotContainsString('Mine alone.', $this->flow->opinionsApi()->list(Flow::request('GET', '/x', Flow::COORDINATOR_TWO), ['routeId' => (string) $route['id']])->getBody());
    }

    public function testItIsThereWhileTheyReviewAndForWhoeverDecidesThereIsNone(): void
    {
        [, $route] = $this->flow->send();
        $this->write($route, Flow::COORDINATOR, 'budget', 'Ask about it.');
        $this->write($route, Flow::COORDINATOR_TWO, 'budget', 'The other coordinator’s.');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'Fine.');
        self::assertNull($this->read($route, Flow::COORDINATOR));
        self::assertNull($this->read($route, Flow::HEAD));

        // Returned with a question: their notes are still there.
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Who pays?');
        self::assertSame(['budget' => 'Ask about it.'], $this->read($route, Flow::COORDINATOR));

        // Sent back to the applicant: they went with it, and the next round starts empty.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'Change the budget.');
        $this->flow->resubmit((int) $route['subject_id']);
        self::assertSame([], $this->read($route, Flow::COORDINATOR));
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM review_notes WHERE used_at IS NULL AND profile_id = ' . Flow::COORDINATOR_TWO));
        self::assertSame(200, $this->write($route, Flow::COORDINATOR, 'budget', 'Better.'));
        self::assertSame(['budget' => 'Better.'], $this->read($route, Flow::COORDINATOR));
    }

    public function testNothingIsHereWhileThePagesAreOff(): void
    {
        [, $route] = $this->flow->send();
        $this->write($route, Flow::COORDINATOR, 'budget', 'Kept.');
        $this->turn(false);
        self::assertNull($this->read($route, Flow::COORDINATOR));
        self::assertSame(404, $this->write($route, Flow::COORDINATOR, 'budget', 'x'));
        $this->turn(true);
        self::assertSame(['budget' => 'Kept.'], $this->read($route, Flow::COORDINATOR));
    }

    public function testOnlyTheFormsOwnQuestionsAndNotTooLong(): void
    {
        [, $route] = $this->flow->send();
        self::assertSame(404, $this->write($route, Flow::COORDINATOR, 'nothing_like_it', 'x'));
        self::assertSame(422, $this->write($route, Flow::COORDINATOR, 'budget', str_repeat('ا', ReviewNotes::MAX + 1)));
        self::assertSame(200, $this->write($route, Flow::COORDINATOR, 'budget', str_repeat('ا', ReviewNotes::MAX)));
        self::assertSame(422, $this->api->write(Flow::request('PUT', '/x', Flow::COORDINATOR, ['field' => 'budget']), ['routeId' => (string) $route['id']])->getStatusCode());
        self::assertSame(401, $this->api->mine(new \Whity\Core\Request('GET', '/x', [], ''), ['routeId' => (string) $route['id']])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, string>|null null for a 404
     */
    private function read(array $route, int $by): ?array
    {
        $response = $this->api->mine(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']]);
        if ($response->getStatusCode() !== 200) {
            self::assertSame(404, $response->getStatusCode());

            return null;
        }

        return Flow::body($response)['data']['notes'];
    }

    /** @param array<string, mixed> $route */
    private function write(array $route, int $by, string $field, string $text): int
    {
        return $this->api->write(Flow::request('PUT', '/x', $by, ['field' => $field, 'text' => $text]), ['routeId' => (string) $route['id']])->getStatusCode();
    }

    private function turn(bool $on): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $on);
    }
}
