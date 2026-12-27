<?php

declare(strict_types=1);

namespace Tests\Integration\Assistant;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentPresetRegistry;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Assistant\AssistantRefusedException;
use Whity\Core\Assistant\AssistantTasks;
use Whity\Core\RBAC\CorePermissions;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * WHIT-1633: a hand-off runs as the person's assistant agent. The calls are
 * faked here (ToolsCallHandler has its own tests); what is real is the agent
 * made from the preset, the person's assignment, the proposals, and the
 * hand-off's status following them.
 */
final class AssistantTasksRealEngineTest extends TestCase
{
    private const OWNER = 101;
    private const CLERK = 202;
    private const TOOL = 'send_accounting_invoice';

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    /** @var list<array{agent: McpPrincipal, tool: string, arguments: array<string, mixed>}> */
    private array $calls = [];
    /** @var list<string> */
    private array $mayManage = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery')");
        foreach ([self::OWNER => 'Amro Saleh', self::CLERK => 'Awss Haddad'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->mayManage = [self::OWNER . ':' . CorePermissions::AGENTS_MANAGE];
        foreach ([self::OWNER, self::CLERK] as $id) {
            array_push($this->mayManage, "{$id}:" . CorePermissions::INVOICES_READ, "{$id}:" . CorePermissions::INVOICES_WRITE);
        }
    }

    /** @param list<array<string, mixed>> $overdue */
    private function tasks(array $overdue): AssistantTasks
    {
        return new AssistantTasks(
            $this->pdo,
            new AgentRepository($this->pdo),
            new AgentAssignmentRepository($this->pdo),
            new AgentPresetRegistry(),
            $this->proposals,
            fn (int $tenant, int $profile, string $permission): bool => in_array("{$profile}:{$permission}", $this->mayManage, true),
            function (McpPrincipal $agent, string $tool, array $arguments): mixed {
                $this->calls[] = ['agent' => $agent, 'tool' => $tool, 'arguments' => $arguments];
                if ($arguments['id'] === 3) {
                    return ['content' => [['type' => 'text', 'text' => 'The email could not go out']], 'isError' => true];
                }
                // Ask first: the real handler stores a proposal and says so.
                $id = $this->proposals->create($agent->tenantId, $agent->agentPrincipalId(), $agent->profileId, $tool, $arguments, $agent->scope, [CorePermissions::INVOICES_WRITE], 'Email an issued invoice to its customer');

                return ['content' => [['type' => 'text', 'text' => (string) json_encode(['proposal' => ['id' => $id, 'status' => 'waiting']])]]];
            },
            static fn (string $method, string $path): ?string => $method === 'POST' && str_contains($path, '/send') ? self::TOOL : null,
            static fn (int $tenant): array => $overdue,
            static fn (int $tenant, int $invoice): ?string => $invoice === 2 ? null : "billing{$invoice}@example.com",
            static fn (int $tenant): string => 'ar',
        );
    }

    public function testTheFirstHandOffAddsTheAssistantAssignsItAndLeavesProposals(): void
    {
        $tasks = $this->tasks([['id' => 1, 'number' => 'INV-1'], ['id' => 2, 'number' => 'INV-2'], ['id' => 3, 'number' => 'INV-3']]);

        $task = $tasks->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);

        $agents = (new AgentRepository($this->pdo))->list(1);
        self::assertCount(1, $agents);
        self::assertSame(AssistantTasks::PRESET, $agents[0]['preset_key']);
        self::assertSame('ask', $agents[0]['grant']['invoices:write']);

        self::assertCount(2, $this->calls, 'the invoice with no email is not sent');
        $agent = $this->calls[0]['agent'];
        self::assertMatchesRegularExpression('/^agent:\d+$/', $agent->agentPrincipalId());
        self::assertSame(self::OWNER, $agent->profileId);
        self::assertSame(['id' => 1, 'to' => 'billing1@example.com', 'lang' => 'ar'], $this->calls[0]['arguments']);

        self::assertSame('waiting', $task['status']);
        self::assertSame(['total' => 3, 'waiting' => 1, 'done' => 0, 'failed' => 2, 'declined' => 0], $task['counts']);
        self::assertSame(['waiting', 'failed', 'failed'], array_column($task['steps'], 'status'));
        self::assertSame('no_email', $task['steps'][1]['error']);
        self::assertSame(1, $this->proposals->countWaiting(1, self::OWNER));
    }

    public function testTheStatusFollowsTheProposalOnceItIsDecided(): void
    {
        $tasks = $this->tasks([['id' => 1, 'number' => 'INV-1']]);
        $task = $tasks->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);
        $proposalId = $task['steps'][0]['proposal_id'];
        self::assertIsInt($proposalId);

        $this->proposals->decide($proposalId, 1, self::OWNER, AgentProposalRepository::APPROVED);
        $this->proposals->recordResult($proposalId, 1, ['content' => [['type' => 'text', 'text' => '{"emailed":true}']]]);

        $list = $tasks->list(1, self::OWNER);
        self::assertSame('done', $list[0]['status']);
        self::assertSame(1, $list[0]['counts']['done']);
    }

    public function testADeclinedProposalDeclinesTheHandOff(): void
    {
        $tasks = $this->tasks([['id' => 1, 'number' => 'INV-1']]);
        $task = $tasks->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);

        $this->proposals->decide((int) $task['steps'][0]['proposal_id'], 1, self::OWNER, AgentProposalRepository::DECLINED);

        self::assertSame('declined', $tasks->find($task['id'], 1, self::OWNER)['status'] ?? null);
    }

    public function testNothingOverdueIsNothingToDo(): void
    {
        $task = $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);

        self::assertSame('nothing_to_do', $task['status']);
        self::assertSame([], $this->calls);
    }

    public function testSomeoneWhoCannotManageAgentsWaitsForTheWorkspacesAssistant(): void
    {
        try {
            $this->tasks([])->start(1, self::CLERK, AssistantTasks::RESEND_OVERDUE);
            self::fail('expected a refusal');
        } catch (AssistantRefusedException $e) {
            self::assertSame(409, $e->status);
        }

        // Once the owner has used it, the clerk gets their own assignment of the same agent.
        $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);
        $task = $this->tasks([['id' => 1, 'number' => 'INV-1']])->start(1, self::CLERK, AssistantTasks::RESEND_OVERDUE);

        self::assertSame('waiting', $task['status']);
        self::assertSame(self::CLERK, $this->calls[0]['agent']->profileId);
        self::assertCount(1, (new AgentRepository($this->pdo))->list(1));
        self::assertSame([], $this->tasks([])->list(1, self::OWNER)[0]['steps'], 'each person sees only their own');
    }

    public function testSomeoneWhoMayNotReadOrSendInvoicesIsToldNothingAboutThem(): void
    {
        $overdue = [['id' => 1, 'number' => 'INV-1'], ['id' => 2, 'number' => 'INV-2']];
        $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);

        foreach ([CorePermissions::INVOICES_READ, CorePermissions::INVOICES_WRITE] as $missing) {
            $all = $this->mayManage;
            $this->mayManage = array_values(array_diff($all, [self::CLERK . ':' . $missing]));
            $this->refused(403, fn () => $this->tasks($overdue)->start(1, self::CLERK, AssistantTasks::RESEND_OVERDUE));
            $this->mayManage = $all;
        }
        self::assertSame([], $this->tasks([])->list(1, self::CLERK));
        self::assertSame([], $this->calls);
    }

    public function testSomeoneWhoStoppedUsingTheAssistantIsNotGivenItBack(): void
    {
        $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);
        $assignments = new AgentAssignmentRepository($this->pdo);
        $agentId = (int) (new AgentRepository($this->pdo))->list(1)[0]['id'];
        $assignments->revoke((int) ($assignments->findFor($agentId, self::OWNER, 1)['id'] ?? 0), 1, self::OWNER);

        $this->refused(409, fn () => $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE));

        self::assertNotNull($assignments->findFor($agentId, self::OWNER, 1)['revoked_at'] ?? null);
    }

    public function testTheAssistantStartsWithOnlyWhatThePersonHolds(): void
    {
        $this->tasks([])->start(1, self::OWNER, AssistantTasks::RESEND_OVERDUE);

        $agentId = (int) (new AgentRepository($this->pdo))->list(1)[0]['id'];
        $grant = (new AgentAssignmentRepository($this->pdo))->findFor($agentId, self::OWNER, 1)['grant'] ?? [];
        self::assertSame(['invoices:read', 'invoices:write'], array_keys($grant));
    }

    /** @param \Closure(): mixed $start */
    private function refused(int $status, \Closure $start): void
    {
        try {
            $start();
            self::fail('expected a refusal');
        } catch (AssistantRefusedException $e) {
            self::assertSame($status, $e->status);
        }
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(AssistantRefusedException::class);
        $this->tasks([])->start(1, self::OWNER, 'payroll.run');
    }
}
