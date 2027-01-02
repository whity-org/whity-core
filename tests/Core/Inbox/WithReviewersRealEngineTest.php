<?php

declare(strict_types=1);

namespace Tests\Core\Inbox;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\MeWaitingApiHandler;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\DocumentRoutingInboxSource;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * An application that waits for a reviewer is not the coordinator's to do
 * (WHIT-2355): it is in a group of its own and in no number, until everybody who
 * was asked has answered or one of them is late.
 */
final class WithReviewersRealEngineTest extends TestCase
{
    private Flow $flow;
    private string $now = '2026-12-22 09:00:00';

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testItIsInNoNumberUntilEverybodyHasAnswered(): void
    {
        [$waits] = $this->sent();
        [$free] = $this->flow->send();
        self::assertSame(2, $this->inbox()['counts']['total']);

        $this->ask($waits, [Flow::REVIEWER, Flow::REVIEWER_TWO]);
        foreach ([Flow::COORDINATOR, Flow::COORDINATOR_TWO] as $who) {
            $inbox = $this->inbox($who);
            self::assertSame([1, [$free], [$waits]], [$inbox['counts']['total'], $this->ids($inbox['data']), $this->ids($inbox['with_others'])]);
            self::assertSame([['key' => 'document_routing', 'label' => $inbox['types'][0]['label'], 'count' => 1]], $inbox['types']);
        }
        $with = $this->inbox()['with_others'][0]['item']['meta']['with_reviewers'];
        sort($with['people']);
        self::assertSame(['people' => ['Reviewer Dana', 'Reviewer Omar'], 'answered' => 0, 'due_at' => '2026-12-28 09:00:00'], $with);

        $this->answer($waits, Flow::REVIEWER);
        $inbox = $this->inbox();
        self::assertSame([1, [$waits]], [$inbox['counts']['total'], $this->ids($inbox['with_others'])]);
        self::assertSame([['Reviewer Dana'], 1], [$inbox['with_others'][0]['item']['meta']['with_reviewers']['people'], $inbox['with_others'][0]['item']['meta']['with_reviewers']['answered']]);

        $this->answer($waits, Flow::REVIEWER_TWO);
        $inbox = $this->inbox();
        self::assertSame([2, []], [$inbox['counts']['total'], $inbox['with_others']]);
        self::assertEqualsCanonicalizing([$free, $waits], $this->ids($inbox['data']));
    }

    public function testItIsTheirsAgainOnTheDayAReviewerIsLate(): void
    {
        [$waits] = $this->sent();
        $this->ask($waits, [Flow::REVIEWER]);
        $this->now = '2026-12-28 08:59:59';
        self::assertSame([0, 1], [$this->inbox()['counts']['total'], count($this->inbox()['with_others'])]);
        $this->now = '2026-12-28 09:00:00';
        self::assertSame([1, []], [$this->inbox()['counts']['total'], $this->inbox()['with_others']]);
    }

    public function testItIsNotAmongWhatIsDoneAndComesOnlyWithTheFirstPage(): void
    {
        [$waits] = $this->sent();
        $this->flow->send();
        $this->flow->send();
        $this->ask($waits, [Flow::REVIEWER]);
        $done = $this->inbox(query: ['state' => 'done']);
        self::assertSame([[], [], []], [$done['data'], $done['types'], $done['with_others']]);

        $first = $this->inbox(query: ['limit' => '1']);
        $next = $this->inbox(query: ['limit' => '1', 'cursor' => $first['next_cursor']]);
        self::assertSame([1, 1, 0], [count($first['with_others']), count($next['data']), count($next['with_others'])]);
        self::assertNotContains($waits, [...$this->ids($first['data']), ...$this->ids($next['data'])]);
    }

    public function testOnlyWhoHoldsItSeesWhoReadsIt(): void
    {
        [$waits] = $this->sent();
        $this->ask($waits, [Flow::REVIEWER]);
        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER] as $other) {
            $inbox = $this->inbox($other);
            self::assertSame([], $inbox['with_others']);
            self::assertStringNotContainsString('Reviewer Omar', (string) json_encode($inbox));
        }
        self::assertSame([], $this->source()->withOthers(Flow::OTHER, Flow::COORDINATOR, 10));
        self::assertSame([], $this->flow->recipients->withReviewers(Flow::OTHER, $this->now));
    }

    public function testWhoeverStandsInCountsItTheSameWay(): void
    {
        [$waits] = $this->sent();
        [$free] = $this->flow->send();
        $this->ask($waits, [Flow::REVIEWER]);
        self::assertIsArray((new AwayService($this->flow->pdo))->start(Flow::TENANT, Flow::COORDINATOR, Flow::MEMBER, gmdate('Y-m-d'), gmdate('Y-m-d', time() + 3 * 86400), ['flows'], null));
        $inbox = $this->inbox(Flow::MEMBER);
        self::assertSame([1, [$free], [$waits]], [$inbox['counts']['total'], $this->ids($inbox['data']), $this->ids($inbox['with_others'])]);
        self::assertSame(Flow::COORDINATOR, $inbox['with_others'][0]['item']['meta']['on_behalf_of']['profile_id']);
    }

    public function testItGoesByWhatItIsAboutAndWhoSentIt(): void
    {
        [$id] = $this->sent();
        $item = $this->inbox()['data'][0]['item'];
        self::assertSame(['Orbit study', 'Grant request', 'Orbit study'], [$item['title'], $item['subtitle'], $item['meta']['headline']]);
        self::assertSame(['person', Flow::APPLICANT, 'Applicant Huda'], [$item['sender']['kind'], $item['sender']['profile_id'], $item['sender']['name']]);

        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"budget\":\"100\"}', reference = 'GR-7', submitted_by_profile_id = NULL WHERE tenant_id = 1 AND id = {$id}");
        $this->flow->pdo->exec('UPDATE document_route_events SET actor_profile_id = NULL WHERE tenant_id = 1');
        $item = $this->inbox()['data'][0]['item'];
        self::assertSame(['Grant request · GR-7', null, 'GR-7'], [$item['title'], $item['meta']['headline'], $item['meta']['reference']]);
        self::assertSame('public', $item['sender']['kind']);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sent(): array
    {
        return $this->flow->send();
    }

    /** @param list<int> $reviewers */
    private function ask(int $submission, array $reviewers): void
    {
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $this->flow->routeOf($submission)['id'], $reviewers, null, null);
    }

    private function answer(int $submission, int $reviewer): void
    {
        foreach ($this->flow->opinionRows->listForRoute((int) $this->flow->routeOf($submission)['id'], Flow::TENANT) as $row) {
            if ($row['reviewer_profile_id'] === $reviewer) {
                $this->flow->opinions->answer(Flow::TENANT, $reviewer, $row['id'], 'Fine.');
            }
        }
    }

    private function source(): DocumentRoutingInboxSource
    {
        return new DocumentRoutingInboxSource($this->flow->recipients, $this->flow->settings, new SubmissionNames($this->flow->pdo), $this->flow->opinionRows, fn (): string => $this->now);
    }

    /**
     * @param array<string, string|null> $query
     * @return array<string, mixed>
     */
    private function inbox(int $who = Flow::COORDINATOR, array $query = []): array
    {
        $sources = new InboxSourceRegistry();
        $sources->registerCoreSource(InboxSourceRegistry::CORE_DOCUMENT_ROUTING, $this->source());
        $response = (new MeWaitingApiHandler($sources, new AgentProposalRepository($this->flow->pdo)))
            ->list(Flow::request('GET', '/api/me/waiting?' . http_build_query(['order' => 'newest'] + $query), $who));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (array $row): int => (int) $row['item']['meta']['subject_id'], $rows);
    }
}
