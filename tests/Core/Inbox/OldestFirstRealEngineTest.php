<?php

declare(strict_types=1);

namespace Tests\Core\Inbox;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Api\MeWaitingApiHandler;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Dashboard\DashboardLayoutRepository;
use Whity\Core\Dashboard\ListOrders;
use Whity\Core\Document\Opinion\OpinionsInboxSource;
use Whity\Core\Document\Routing\DocumentRoutingInboxSource;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Form\SubmissionRouteMoves;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;
use Whity\Storage\StorageDriverInterface;

/**
 * Reviewing in the order people applied (WHIT-2151): the Inbox's To do and a
 * form's responses, oldest first, on the real engine. A form keeps its place when
 * it is moved to another route or sent again after changes.
 */
final class OldestFirstRealEngineTest extends TestCase
{
    private Flow $flow;
    private ListOrders $orders;
    private InboxSourceRegistry $sources;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        $this->orders = new ListOrders($this->flow->pdo, $this->flow->settings);
        $names = new SubmissionNames($this->flow->pdo);
        $this->sources = new InboxSourceRegistry();
        $this->sources->registerCoreSource('document_routing', new DocumentRoutingInboxSource($this->flow->recipients, $this->flow->settings, $names));
        $this->sources->registerCoreSource('opinions', new OpinionsInboxSource($this->flow->opinionRows, $names));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheFirstWhoAppliedIsFirstEvenAfterAMoveAndASecondSending(): void
    {
        $first = $this->sent('2026-12-01 08:00:00');
        $second = $this->sent('2026-12-02 08:00:00');
        $third = $this->sent('2026-12-03 08:00:00');
        $fourth = $this->sent('2026-12-04 08:00:00');

        // The second is sent back and sent again; then the first is moved to another route.
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $this->flow->routeOf($second), 'Add the budget.', RouteResume::SENDER);
        self::assertNotContains($second, $this->ids($this->inbox('oldest')));
        $this->flow->resubmit($second);
        $this->move([$first, $third]);

        self::assertSame('2026-12-02 08:00:00', substr((string) ($this->flow->submissions->find(Flow::TENANT, $second)['submitted_at'] ?? ''), 0, 19));
        self::assertSame([$first, $second, $third, $fourth], $this->ids($this->inbox('oldest')));
        self::assertNotSame([$fourth, $third, $second, $first], $this->ids($this->inbox('newest')), 'newest first goes by when each arrived');
        self::assertSame('2026-12-01 08:00:00', substr((string) $this->inbox('oldest')['data'][0]['item']['meta']['sent_at'], 0, 19));

        self::assertSame([$first, $second, $third, $fourth], $this->responses('oldest')['ids']);
        self::assertSame([$fourth, $third, $second, $first], $this->responses('newest')['ids']);
        self::assertSame([$fourth, $third, $second, $first], $this->responses(null)['ids']);
        self::assertSame([$third, $fourth], $this->responses('oldest', '&limit=2&offset=2')['ids']);
    }

    public function testPagesGoThroughEveryRowOnceWithTheUrgentOnesOnTop(): void
    {
        $ids = [];
        foreach (['05', '03', '04', '03'] as $day) {
            $ids[] = $this->sent("2026-12-{$day} 08:00:00");
        }
        $this->sources->registerCoreSource('payments', $this->items([['9', '2026-12-20 08:00:00', true], ['8', '2026-12-10 08:00:00', true]]));
        $this->sources->registerCoreSource('crm', $this->items([['7', '2026-12-04 07:00:00', false]]));
        // An opinion counts from the day the form was sent, too.
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR_TWO, (int) $this->flow->routeOf($ids[0])['id'], [Flow::REVIEWER], null, null);
        self::assertStringStartsWith('2026-12-05', $this->inbox('oldest', ['source' => 'opinions'], Flow::REVIEWER)['data'][0]['item']['meta']['sent_at']);

        foreach ([1, 2, 3, 100] as $size) {
            $seen = [];
            $cursor = null;
            do {
                $page = $this->inbox('oldest', ['limit' => (string) $size] + ($cursor === null ? [] : ['cursor' => $cursor]));
                $seen = [...$seen, ...array_map(static fn (array $row): string => $row['source'] . ':' . ($row['item']['meta']['subject_id'] ?? $row['item']['id']), $page['data'])];
                $cursor = $page['next_cursor'];
            } while ($cursor !== null && count($seen) < 20);

            self::assertSame(
                ['payments:8', 'payments:9', "document_routing:{$ids[1]}", "document_routing:{$ids[3]}", 'crm:7', "document_routing:{$ids[2]}", "document_routing:{$ids[0]}"],
                $seen,
                "in pages of {$size}"
            );
        }
        self::assertSame(['crm'], array_column($this->inbox('oldest', ['source' => 'crm'])['data'], 'source'));
    }

    public function testALongListKeepsTheOldestAndTheUrgentAndSaysItIsCut(): void
    {
        $rows = [['5000', '2026-12-20 08:00:00', true]];
        for ($n = 1500; $n >= 1; $n--) {
            $rows[] = [(string) $n, gmdate('Y-m-d H:i:s', 1764547200 + $n * 60), false];
        }
        $this->sources->registerCoreSource('crm', $this->items($rows));

        $page = $this->inbox('oldest', ['limit' => '3']);

        self::assertSame(['5000', '1', '2'], array_map(static fn (array $row): string => $row['item']['id'], $page['data']));
        self::assertSame(['crm'], $page['truncated']);
        self::assertSame(1501, $page['counts']['total']);
    }

    public function testTheWorkspaceStartsItAndThePersonDecides(): void
    {
        $old = $this->sent('2026-12-01 08:00:00');
        $new = $this->sent('2026-12-02 08:00:00');
        self::assertSame(['newest', 'newest'], [$this->inbox('chosen')['order'], $this->responses('chosen')['order']]);

        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::LISTS_START_ORDER, 'oldest');
        self::assertSame(['oldest', [$old, $new]], [$this->inbox('chosen')['order'], $this->ids($this->inbox('chosen'))]);
        self::assertSame(['order' => 'oldest', 'ids' => [$old, $new]], $this->responses('chosen'));
        self::assertSame('newest', $this->responses(null)['order'], 'a client that asks for nothing gets what it always got');

        $this->orders->choose(Flow::TENANT, Flow::COORDINATOR, ListOrders::INBOX, 'newest');
        self::assertSame('newest', $this->inbox('chosen')['order']);
        self::assertSame('oldest', $this->responses('chosen')['order'], 'each list has its own');
        self::assertSame('oldest', $this->inbox('chosen', [], Flow::COORDINATOR_TWO)['order'], 'only theirs');
        self::assertNull($this->orders->chosen(Flow::OTHER, Flow::COORDINATOR, ListOrders::INBOX));
        self::assertSame('newest', $this->orders->of(Flow::OTHER, Flow::COORDINATOR, ListOrders::INBOX));

        // Arranging Home leaves it alone.
        (new DashboardLayoutRepository($this->flow->pdo))->replace(Flow::TENANT, Flow::COORDINATOR, ['crm'], [['key' => 'crm', 'hidden' => false, 'size' => null]]);
        self::assertSame('newest', $this->orders->chosen(Flow::TENANT, Flow::COORDINATOR, ListOrders::INBOX));
    }

    public function testAPageGoesOnInTheOrderItBeganAndDoneStaysNewestFirst(): void
    {
        $ids = [$this->sent('2026-12-01 08:00:00'), $this->sent('2026-12-02 08:00:00'), $this->sent('2026-12-03 08:00:00')];
        $this->orders->choose(Flow::TENANT, Flow::COORDINATOR, ListOrders::INBOX, 'oldest');
        $cursor = $this->inbox('chosen', ['limit' => '1'])['next_cursor'];
        $this->orders->choose(Flow::TENANT, Flow::COORDINATOR, ListOrders::INBOX, 'newest');
        $rest = $this->inbox('chosen', ['cursor' => $cursor]);
        self::assertSame(['oldest', [$ids[1], $ids[2]]], [$rest['order'], $this->ids($rest)]);

        self::assertSame(422, $this->ask('newest', ['cursor' => $cursor])->getStatusCode());
        self::assertSame(422, $this->ask('oldest', ['cursor' => $this->inbox('newest', ['limit' => '1'])['next_cursor']])->getStatusCode());
        self::assertSame(422, $this->ask('chosen', ['cursor' => 'nonsense'])->getStatusCode());

        foreach ([0, 1] as $n) {
            $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->flow->routeOf($ids[$n]), RouteAction::FORWARDED, null);
        }
        $done = $this->inbox('oldest', ['state' => 'done']);
        self::assertSame(['newest', [$ids[1], $ids[0]]], [$done['order'], $this->ids($done)]);
    }

    private function sent(string $at): int
    {
        [$id] = $this->flow->send();
        $this->flow->pdo->prepare('UPDATE form_submissions SET submitted_at = ? WHERE id = ?')->execute([$at, $id]);

        return $id;
    }

    /** @param list<int> $ids */
    private function move(array $ids): void
    {
        $f = $this->flow;
        $moves = new SubmissionRouteMoves($f->pdo, $f->submissions, $f->templates, $f->router, $f->routes, $f->steps, $f->events, $f->recipients, $f->settings, new AuditLogger($f->pdo));
        $moved = $moves->run(Flow::TENANT, $f->formId, $f->template([], 'Another route'), $ids, true, Flow::HEAD);
        self::assertSame([true, true], array_column($moved, 'can_move'));
    }

    /** @param array<string, string> $query */
    private function ask(string $order, array $query, int $profileId = Flow::COORDINATOR): \Whity\Core\Response
    {
        $handler = new MeWaitingApiHandler($this->sources, new AgentProposalRepository($this->flow->pdo), orders: $this->orders);

        return $handler->list(Flow::request('GET', '/api/me/waiting?' . http_build_query(['order' => $order] + $query), $profileId));
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function inbox(string $order, array $query = [], int $profileId = Flow::COORDINATOR): array
    {
        $response = $this->ask($order, $query, $profileId);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response);
    }

    /**
     * @param array<string, mixed> $page
     * @return list<int> the forms, by submission
     */
    private function ids(array $page): array
    {
        return array_values(array_map(static fn (array $row): int => $row['item']['meta']['subject_id'], $page['data']));
    }

    /** @return array{order: string, ids: list<int>} */
    private function responses(?string $order, string $more = ''): array
    {
        $f = $this->flow;
        $handler = new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, new FormUploadRepository($f->pdo), $this->createStub(StorageDriverInterface::class), orders: $this->orders);
        $response = $handler->list(Flow::request('GET', "/api/form-submissions?form_id={$f->formId}" . ($order === null ? '' : "&order={$order}") . $more, Flow::COORDINATOR));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = Flow::body($response);

        return ['order' => $body['order'], 'ids' => array_column($body['data'], 'id')];
    }

    /** @param list<array{0: string, 1: string, 2: bool}> $rows id, when, urgent; in the order a source lists them */
    private function items(array $rows): InboxSource
    {
        return new class ($rows) implements InboxSource {
            /** @param list<array{0: string, 1: string, 2: bool}> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            public function label(): string
            {
                return 'Items';
            }

            public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
            {
                return array_map(
                    static fn (array $row): InboxItem => new InboxItem($row[0], 'Item', null, $row[1], null, null, null, urgent: $row[2]),
                    array_slice($this->rows, $offset, $limit)
                );
            }

            public function count(int $tenantId, int $profileId, bool $openOnly): int
            {
                return count($this->rows);
            }
        };
    }
}
