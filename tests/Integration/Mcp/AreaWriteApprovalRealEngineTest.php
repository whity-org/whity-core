<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\PaymentWall;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;

/**
 * WHIT-1670: a toolset that declared `writesNeedApproval` turns a write from a
 * person's own AI app into a proposal they accept; reads and other toolsets
 * run as before, and accepting runs the write once.
 */
final class AreaWriteApprovalRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const PLUGIN = 'Plugins\\Exams\\ExamsPlugin';

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private ToolsCallHandler $toolsCall;
    private AgentProposalsApiHandler $inbox;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                             VALUES (?, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([self::RANA]);
        SchemaFromMigrations::syncSequences($this->pdo);

        $authored = new AuthoredToolRegistry();
        self::assertSame([], $authored->registerToolsets([
            ['id' => '', 'title' => 'Exams', 'description' => 'Exams and their questions.', 'guided' => true],
            ['id' => 'grading', 'title' => 'Grading', 'description' => 'Grade exams.', 'writesNeedApproval' => true],
        ], self::PLUGIN));
        $tool = fn (string $name, string $toolset, bool $readOnly): array => [
            'name'               => $name,
            'description'        => "Does {$name}.",
            'inputSchema'        => ['type' => 'object', 'properties' => ['exam' => ['type' => 'integer']]],
            'handler'            => fn (): array => ['ran' => $this->ran[] = $name],
            'requiredPermission' => 'exams:manage',
            'toolset'            => $toolset,
            'annotations'        => ['readOnlyHint' => $readOnly],
        ];
        self::assertNull($authored->register($tool('exams_grade', 'grading', false), self::PLUGIN));
        self::assertNull($authored->register($tool('exams_grades', 'grading', true), self::PLUGIN));
        self::assertNull($authored->register($tool('exams_rename', 'exams', false), self::PLUGIN));

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $tokens = $this->createMock(TokenValidator::class);
        // A person's own AI app, signed in through an outside authorization server.
        $tokens->method('validateBearerForMcp')->willReturn(
            new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:token-1'),
        );

        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->toolsCall = new ToolsCallHandler(new ToolDeriver([], [], new Router(''), static fn (string $m): null => null), new Router(''), $roles, $tokens, authoredTools: $authored, proposals: $this->proposals);
        $this->inbox     = new AgentProposalsApiHandler($this->proposals, $this->toolsCall);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAWriteInAnApprovalAreaWaitsAndRunsOnceAccepted(): void
    {
        $result   = ($this->toolsCall)(['name' => 'exams_grade', 'arguments' => ['exam' => 7]], 'bearer');
        $proposal = json_decode($result['content'][0]['text'], true)['proposal'];

        self::assertSame([], $this->ran, 'nothing ran yet');
        self::assertSame('waiting', $proposal['status']);
        $stored = $this->proposals->find($proposal['id'], self::TENANT);
        self::assertIsArray($stored);
        self::assertSame(self::RANA, $stored['on_behalf_of_profile_id']);
        self::assertSame('oauth:token-1', $stored['agent_principal_id']);

        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], '');
        $request->user = (object) ['profile_id' => self::RANA];
        self::assertSame(200, $this->inbox->approve($request, ['id' => (string) $proposal['id']])->getStatusCode());
        self::assertSame(['exams_grade'], $this->ran);
    }

    public function testAskingAgainIsTheSameProposal(): void
    {
        $first  = json_decode(($this->toolsCall)(['name' => 'exams_grade', 'arguments' => ['exam' => 7]], 'bearer')['content'][0]['text'], true)['proposal'];
        $second = json_decode(($this->toolsCall)(['name' => 'exams_grade', 'arguments' => ['exam' => 7]], 'bearer')['content'][0]['text'], true)['proposal'];

        self::assertSame($first['id'], $second['id']);
        self::assertTrue($second['alreadyWaiting'] ?? false);
    }

    public function testAPersonsOwnUndoRunsAndDoesNotWait(): void
    {
        $person = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'session', ['tools:call'], 'undo:1');
        $this->toolsCall->undo($person, ['inverse' => ['operation' => 'exams_grade', 'arguments' => ['exam' => 7]]]);

        self::assertSame(['exams_grade'], $this->ran);
        $waiting = $this->pdo->query('SELECT COUNT(*) FROM agent_proposals');
        self::assertNotFalse($waiting);
        self::assertSame(0, (int) $waiting->fetchColumn());
    }

    public function testReadsAndOtherAreasRunAtOnce(): void
    {
        ($this->toolsCall)(['name' => 'exams_grades', 'arguments' => ['exam' => 7]], 'bearer');
        ($this->toolsCall)(['name' => 'exams_rename', 'arguments' => ['exam' => 7]], 'bearer');

        self::assertSame(['exams_grades', 'exams_rename'], $this->ran);
    }

    /** @return iterable<string, array{0: string}> */
    public static function endedPlans(): iterable
    {
        yield 'limited to reading' => [SubscriptionService::MODE_BLOCK_WRITES];
        yield 'locked' => [SubscriptionService::MODE_BLOCK_ALL];
    }

    /** What waited when the plan ended doesn't run, and still waits when the plan is renewed. */
    #[DataProvider('endedPlans')]
    public function testAWaitingRequestDoesNotRunOnceThePlanEnded(string $mode): void
    {
        $subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)));
        $wall          = new PaymentWall($subscriptions, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES);
        $this->toolsCall->setPaymentWall($wall);
        $ask = fn (int $exam): int => json_decode(($this->toolsCall)(['name' => 'exams_grade', 'arguments' => ['exam' => $exam]], 'bearer')['content'][0]['text'], true)['proposal']['id'];
        $one = $ask(7);
        $two = $ask(8);
        $approve = function (int $id): Response {
            $request       = new Request('POST', "/api/v1/me/agent-proposals/{$id}/approve", ['Content-Type' => 'application/json'], '');
            $request->user = (object) ['profile_id' => self::RANA];

            return $this->inbox->approve($request, ['id' => (string) $id]);
        };
        $onScreen = fn (int $id): \Whity\Sdk\Http\Response => $wall->handle(new \Whity\Sdk\Http\Request('POST', "/api/v1/me/agent-proposals/{$id}/approve"), static fn (): Response => $approve($id));

        $subscriptions->setSubscription(self::TENANT, ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => $mode]);
        self::assertSame(402, $onScreen($one)->getStatusCode());
        self::assertSame('waiting', $this->proposals->find($one, self::TENANT)['status'] ?? null);

        // The call itself is refused too, however its approval got there.
        self::assertStringContainsString('plan has ended', $approve($two)->getBody());
        self::assertSame([], $this->ran);

        $subscriptions->setSubscription(self::TENANT, ['status' => SubscriptionService::STATUS_ACTIVE]);
        self::assertSame(200, $onScreen($one)->getStatusCode());
        self::assertSame(['exams_grade'], $this->ran);
    }
}
