<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\ProposalList;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;

/**
 * WHIT-1766: an app asks for up to 50 calls of one operation as one card. The
 * person keeps or leaves out each, and what they keep runs one by one.
 */
final class ListApprovalRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;
    private const PLUGIN = 'Plugins\\Lessons\\LessonsPlugin';

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private DiscoveryTools $discovery;
    private AgentProposalsApiHandler $inbox;
    private McpPrincipal $caller;
    private bool $mayManage = true;

    /** @var list<int> */
    private array $ran = [];
    /** @var list<int> */
    private array $broken = [];
    /** @var list<array{action: string, metadata: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        foreach ([self::RANA, self::OMAR] as $id) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, 'Someone', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $authored = new AuthoredToolRegistry();
        self::assertSame([], $authored->registerToolsets([['id' => '', 'title' => 'Lessons', 'description' => 'Questions.']], self::PLUGIN));
        $tool = fn (string $name, string $permission, bool $readOnly = false): array => [
            'name'               => $name,
            'description'        => 'Approve a question',
            'inputSchema'        => ['type' => 'object', 'properties' => ['question' => ['type' => 'integer'], 'access_code' => ['type' => 'string']], 'required' => ['question']],
            'handler'            => function (array $arguments): array {
                if (in_array($arguments['question'], $this->broken, true)) {
                    throw new McpException(ErrorCode::FORBIDDEN, 'This question is locked.');
                }
                $this->ran[] = $arguments['question'];
                return ['ok' => true];
            },
            'requiredPermission' => $permission,
            'annotations'        => ['readOnlyHint' => $readOnly],
        ];
        self::assertNull($authored->register($tool('lessons_approve', 'lessons:manage'), self::PLUGIN));
        self::assertNull($authored->register($tool('lessons_read', 'lessons:manage', true), self::PLUGIN));
        self::assertNull($authored->register($tool('lessons_delete', 'lessons:delete'), self::PLUGIN));
        self::assertNull($authored->register($tool('lessons_review', 'forms:review'), self::PLUGIN));

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayManage);
        $this->caller = self::app('token-1');
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);

        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $context): void {
            $this->audited[] = ['action' => $action, 'metadata' => $context['metadata'] ?? []];
        });

        $previews = new ProposalDiffRegistry();
        $previews->register('lessons_approve', static fn (array $a): array => [['label' => 'Question', 'after' => "Why does bread rise? ({$a['question']})"]]);

        $router          = new Router('');
        $deriver         = new ToolDeriver([], [], $router, static fn (string $m): null => null);
        $this->proposals = new AgentProposalRepository($this->pdo);
        $actions         = new AgentActionRepository($this->pdo);
        $calls           = new ToolsCallHandler($deriver, $router, $roles, $tokens, auditLogger: $audit, authoredTools: $authored, proposals: $this->proposals, proposalDiffs: $previews, actions: $actions, approvalsUrl: 'https://learnco.test/admin/approvals');
        $this->discovery = new DiscoveryTools(new ToolsListHandler($deriver, $roles, $tokens, $authored), $calls, $tokens, proposals: $this->proposals);
        $this->inbox     = new AgentProposalsApiHandler($this->proposals, $calls, $audit, actions: $actions);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAListIsOneCardAndRunsWhatThePersonKept(): void
    {
        $answer = $this->ask([3, 5, 8]);
        self::assertSame([], $this->ran, 'Nothing runs before the person approves.');
        self::assertSame('https://learnco.test/admin/approvals', $answer['proposal']['approveAt']);
        self::assertStringContainsString('do not make these calls one by one', $answer['message']);

        $card = $this->inboxList()[0];
        self::assertSame('Approve a question × 3', $card['summary']);
        self::assertSame(['Why does bread rise? (3)', 'Why does bread rise? (5)', 'Why does bread rise? (8)'], array_column($card['items'], 'name'));

        // The person unticks the second one.
        [$status, $done] = $this->approve($answer['proposal']['id'], [1, 3]);
        self::assertSame(200, $status);
        self::assertSame([3, 8], $this->ran);
        self::assertSame(['done', 'left_out', 'done'], array_column($done['items'], 'status'));
        self::assertNull($done['action'], 'Undo is per item, never one for the list.');

        $entry = array_values(array_filter($this->audited, static fn (array $a): bool => $a['action'] === 'agent.proposal.approved'))[0]['metadata'];
        self::assertSame([['item' => 2, 'name' => 'Why does bread rise? (5)', 'outcome' => 'left_out']], $entry['left_out']);
        self::assertSame(2, $entry['done']);
        // Each run is in the trail and in the activity on its own, by name.
        self::assertCount(2, array_filter($this->audited, static fn (array $a): bool => $a['action'] === 'mcp.tools.call' && ($a['metadata']['outcome'] ?? '') === 'ok'));
        $activity = $this->pdo->prepare('SELECT summary FROM agent_actions ORDER BY id');
        $activity->execute();
        self::assertSame(['Approve a question · Why does bread rise? (3)', 'Approve a question · Why does bread rise? (8)'], $activity->fetchAll(PDO::FETCH_COLUMN));

        // The app reads what was left out, after signing in again.
        $this->caller = self::app('token-2');
        $read = $this->call('get_proposal', ['id' => $answer['proposal']['id']]);
        self::assertSame([2], $read['proposal']['leftOut']);
        self::assertStringContainsString('Do not ask for them again', $read['proposal']['message']);

        self::assertSame(409, $this->approve($answer['proposal']['id'], [2])[0], 'Decided once.');
        self::assertSame([3, 8], $this->ran);
    }

    public function testApprovingNeedsTheItemsThePersonSaw(): void
    {
        $id = $this->ask([1, 2])['proposal']['id'];

        foreach ([null, [], [0], [3], ['1']] as $items) {
            self::assertSame(422, $this->approve($id, $items)[0]);
        }
        $together = $this->request(['ids' => [$id]]);
        self::assertSame([['id' => $id, 'reason' => 'open_on_its_own']], json_decode($this->inbox->bulkApprove($together)->getBody(), true)['data']['refused']);
        self::assertSame(404, $this->inbox->approve($this->request(['items' => [1]], self::OMAR), ['id' => (string) $id])->getStatusCode());
        self::assertSame([], $this->ran);
    }

    public function testOneFailureGoesOnAndFiveInARowStop(): void
    {
        $this->broken = [2];
        $first = $this->approve($this->ask([1, 2, 3])['proposal']['id'], [1, 2, 3])[1];
        self::assertSame(['done', 'refused', 'done'], array_column($first['items'], 'status'));
        self::assertSame('This question is locked.', $first['items'][1]['message']);
        self::assertFalse($first['result']['isError']);

        $this->broken = range(10, 16);
        $second = $this->approve($this->ask(range(10, 16))['proposal']['id'], range(1, 7))[1];
        self::assertSame(['refused', 'refused', 'refused', 'refused', 'refused', 'not_run', 'not_run'], array_column($second['items'], 'status'));
        self::assertTrue($second['result']['isError']);
    }

    public function testTodaysPermissionsDecideWhatRuns(): void
    {
        $id = $this->ask([1])['proposal']['id'];
        $this->mayManage = false;

        self::assertSame('refused', $this->approve($id, [1])[1]['items'][0]['status']);
        self::assertSame([], $this->ran);
    }

    public function testAListThatCannotRunIsNeverShown(): void
    {
        $refused = [
            'Item 2: it is the same as item 1' => ['lessons_approve', [['question' => 1], ['question' => 1]]],
            'Item 2: Invalid arguments'        => ['lessons_approve', [['question' => 1], ['question' => 'x']]],
            'only reads'                       => ['lessons_read', [['question' => 1]]],
            'confirms it is them'              => ['lessons_delete', [['question' => 1]]],
            'each application is decided'      => ['lessons_review', [['question' => 1, 'action' => 'approve']]],
            '1 to 50'                          => ['lessons_approve', array_map(static fn (int $q): array => ['question' => $q], range(1, 51))],
            'No operation'                     => ['lessons_nothing', [['question' => 1]]],
        ];
        foreach ($refused as $why => [$operation, $items]) {
            $result = $this->discovery->call(['name' => 'call_operation_for_list', 'arguments' => ['operationId' => $operation, 'items' => $items]], 'bearer');
            self::assertTrue($result['isError'] ?? false, $why);
            self::assertStringContainsString($why, $result['content'][0]['text']);
        }
        $this->mayManage = false;
        $result = $this->discovery->call(['name' => 'call_operation_for_list', 'arguments' => ['operationId' => 'lessons_approve', 'items' => [['question' => 1]]]], 'bearer');
        self::assertStringContainsString('Not allowed', $result['content'][0]['text']);
        self::assertSame([], $this->inboxList());
    }

    public function testTheSameListIsAskedForOnce(): void
    {
        $first = $this->ask([1, 2])['proposal'];
        $this->caller = self::app('token-2');
        $again = $this->ask([1, 2])['proposal'];
        self::assertSame($first['id'], $again['id']);
        self::assertTrue($again['alreadyWaiting']);

        // Another app of the same person neither gets it back nor can read it.
        $this->caller = self::app('token-3', 'other-app');
        self::assertNotSame($first['id'], $this->ask([1, 2])['proposal']['id']);
        $read = $this->discovery->call(['name' => 'get_proposal', 'arguments' => ['id' => $first['id']]], 'bearer');
        self::assertTrue($read['isError'] ?? false);
    }

    public function testAnItemWithoutANameShowsWhatItCarries(): void
    {
        $item = ProposalList::present(['status' => 'waiting', 'item_list' => ['items' => [
            ['arguments' => ['question' => 12, 'access_code' => 'secret-value'], 'name' => null, 'diff' => null, 'status' => 'waiting'],
        ]]])[0] ?? [];
        self::assertNull($item['name']);
        self::assertSame(['question' => 12, 'access_code' => '•••'], $item['arguments']);
    }

    public function testDecisionsAreOneSwitch(): void
    {
        $route = '/api/v1/routes/{routeId:\d+}/actions';
        self::assertTrue(ProposalList::mustBeDecidedAlone($route, null, ['action' => 'approve']));
        self::assertFalse(ProposalList::mustBeDecidedAlone($route, null, ['action' => 'approve'], ['approve']));
        self::assertTrue(ProposalList::mustBeDecidedAlone($route, null, ['action' => 'reject'], ['approve']));
        self::assertFalse(ProposalList::mustBeDecidedAlone('/api/v1/calendar/bookings/{id:\d+}', 'calendar:manage', []));
    }

    private static function app(string $token, string $client = 'app-1'): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:' . $token, clientId: $client);
    }

    /**
     * @param list<int> $questions
     * @return array<string, mixed>
     */
    private function ask(array $questions): array
    {
        return $this->call('call_operation_for_list', ['operationId' => 'lessons_approve', 'items' => array_map(static fn (int $q): array => ['question' => $q], $questions)]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments): array
    {
        $result = $this->discovery->call(['name' => $tool, 'arguments' => $arguments], 'bearer');
        self::assertFalse($result['isError'] ?? false, $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function approve(int $id, mixed $items): array
    {
        $response = $this->inbox->approve($this->request($items === null ? [] : ['items' => $items]), ['id' => (string) $id]);

        return [$response->getStatusCode(), json_decode($response->getBody(), true)['data'] ?? []];
    }

    /** @return list<array<string, mixed>> */
    private function inboxList(): array
    {
        return json_decode($this->inbox->list($this->request([]))->getBody(), true)['data'];
    }

    /** @param array<string, mixed> $body */
    private function request(array $body, int $profile = self::RANA): Request
    {
        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profile];

        return $request;
    }
}
