<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Api\DataTypesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Agent\DraftVersions;
use Whity\Core\Audit\SecretFields;
use Whity\Core\DataType\DataTypeLifecycleService;
use Whity\Core\DataType\DataTypeRegistry;
use Whity\Core\DataType\GatedDataTypeLifecycle;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Plugin\Tenant\WorkspacePluginProposalDiffs;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolSurfaceRequest;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\OpenAPI\CoreApiSchemas;
use Whity\Sdk\Http\Response;

/**
 * "Ask first" made real (WHIT-784; register 7.5a, 7.5b; owner decisions 10
 * and 12): an agent's Ask-first call is stored, not run; the person it acts
 * for approves, edits or declines; approval runs it once, re-checked.
 */
final class AgentProposalsRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private ToolsCallHandler $toolsCall;
    private AgentProposalsApiHandler $inbox;
    private bool $ranaMayManageForms = true;

    public const GOOD_CODE = '123456';

    /** When set, the only purpose the stand-in check accepts. */
    private ?string $goodPurpose = null;

    /** @var list<array<string, mixed>> */
    private array $created = [];

    /** @var list<string> the drafts an approved call issued or sent */
    private array $handedOver = [];
    private Invoices $invoices;
    private Quotes $quotes;
    private ToolDeriver $deriver;

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $router = new Router('');
        $router->registerUnversioned('POST', '/api/forms', function (Request $request): Response {
            $this->created[] = $sent = (array) json_decode($request->getBody(), true);
            if (($sent['name'] ?? null) === 'Refused') {
                return Response::error('The server refused ' . $request->getBody(), 422, ['password' => $sent['password'] . ' is wrong']);
            }
            return Response::json(['id' => count($this->created)], 201);
        }, null, null, 'forms:manage');
        $deriver = new ToolDeriver([[
            'method' => 'POST', 'path' => '/api/forms', 'requiredPermission' => 'forms:manage',
            'schema' => ['summary' => 'Create a form', 'tags' => ['forms'], 'request' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'door' => ['type' => 'string', 'writeOnly' => true]], 'required' => ['name']]],
        ]], [], $router, static fn (string $m): null => null);

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->ranaMayManageForms);
        $tokens = $this->createMock(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn(
            new McpPrincipal(self::RANA, self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-billing-assistant'),
        );

        $this->proposals = new AgentProposalRepository($this->pdo, secretFields: static fn (string $tool): array => SecretFields::markedIn($deriver->toolFor($tool)['inputSchema'] ?? []));
        $this->toolsCall = new ToolsCallHandler($deriver, $router, $roles, $tokens, proposals: $this->proposals);
        $this->inbox     = new AgentProposalsApiHandler($this->proposals, $this->toolsCall);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAnAskFirstCallIsStoredNotRun(): void
    {
        $result = ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => 'Leave request']], 'bearer');

        self::assertSame([], $this->created, 'nothing ran');
        $proposal = json_decode($result['content'][0]['text'], true)['proposal'];
        self::assertSame('waiting', $proposal['status']);
        self::assertSame(['forms:manage'], $proposal['permissions']);

        $stored = $this->stored($proposal['id'], self::TENANT);
        self::assertSame(self::RANA, $stored['on_behalf_of_profile_id']);
        self::assertSame('jti-billing-assistant', $stored['agent_principal_id']);
        self::assertSame(['name' => 'Leave request'], $stored['arguments']);
    }

    public function testTheInboxNamesTheAgentByItsCredential(): void
    {
        $this->pdo->prepare("INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, principal_kind, scope, expires_at, created_at)
                             VALUES ('jti-billing-assistant', ?, ?, 'Billing assistant', 'ai-agent', '[]', '2099-01-01 00:00:00', CURRENT_TIMESTAMP)")
            ->execute([self::RANA, self::TENANT]);
        ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => 'Leave request']], 'bearer');

        $listed = json_decode($this->inbox->list($this->as(self::RANA))->getBody(), true)['data'][0];

        self::assertSame(['name' => 'Billing assistant', 'nameAr' => null], $listed['agent']);
        self::assertArrayNotHasKey('agent_principal_id', $listed, 'the credential id stays server-side');
    }

    public function testAPausedAgentsProposalCanBeDeclinedButRunsOnlyOnceResumed(): void
    {
        $this->pdo->exec("INSERT INTO agents (id, tenant_id, slug, name, status) VALUES (7, 1, 'billing', 'Billing assistant', 'active')");
        $this->pdo->prepare('INSERT INTO agent_assignments (id, tenant_id, agent_id, profile_id) VALUES (31, 1, 7, ?)')->execute([self::RANA]);
        $agents      = new AgentRepository($this->pdo);
        $assignments = new AgentAssignmentRepository($this->pdo);
        $inbox       = new AgentProposalsApiHandler($this->proposals, $this->toolsCall, null, $assignments);
        $propose     = fn (): int => $this->proposals->create(self::TENANT, 'agent:31', self::RANA, 'post_api_forms', ['name' => 'Leave request'], ['tools:call'], ['forms:manage'], 'Create a form');
        $first       = $propose();
        $second      = $propose();

        $agents->setPaused(7, self::TENANT, true, self::RANA);

        $approve = $inbox->approve($this->as(self::RANA), ['id' => (string) $first]);
        self::assertSame([409, 'agent_paused'], self::refusal($approve));
        self::assertStringContainsString('paused', $approve->getBody());
        self::assertSame([], $this->created, 'nothing ran');
        self::assertSame('waiting', $this->stored($first, self::TENANT)['status'], 'and it keeps waiting');

        $this->pdo->exec('DELETE FROM agent_assignments WHERE id = 31');
        self::assertSame([409, 'agent_not_granted'], self::refusal($inbox->approve($this->as(self::RANA), ['id' => (string) $first])));
        $this->pdo->prepare('INSERT INTO agent_assignments (id, tenant_id, agent_id, profile_id) VALUES (31, 1, 7, ?)')->execute([self::RANA]);
        self::assertTrue(json_decode($inbox->list($this->as(self::RANA))->getBody(), true)['data'][0]['agentPaused']);

        self::assertSame(200, $inbox->decline($this->as(self::RANA), ['id' => (string) $second])->getStatusCode(), 'a person can still say no');

        $agents->setPaused(7, self::TENANT, false, self::RANA);

        self::assertSame(200, $inbox->approve($this->as(self::RANA), ['id' => (string) $first])->getStatusCode(), $approve->getBody());
        self::assertCount(1, $this->created, 'resumed, it runs');
    }

    public function testAWorkspaceAgentIsNamedByItsDefinitionEvenOnceRetired(): void
    {
        $this->pdo->exec("INSERT INTO agents (id, tenant_id, slug, name, name_ar, status)
                          VALUES (7, 1, 'billing', 'Billing assistant', 'مساعد الفواتير', 'archived')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Example Clinic', 'example-clinic')");
        $this->pdo->exec("INSERT INTO agents (id, tenant_id, slug, name) VALUES (8, 2, 'front-desk', 'Front desk')");
        $this->pdo->prepare('INSERT INTO agent_assignments (id, tenant_id, agent_id, profile_id, revoked_at) VALUES (31, 1, 7, ?, CURRENT_TIMESTAMP)')->execute([self::RANA]);
        $this->pdo->prepare('INSERT INTO agent_assignments (id, tenant_id, agent_id, profile_id) VALUES (32, 2, 8, ?)')->execute([self::RANA]);

        self::assertSame(
            ['agent:31' => ['name' => 'Billing assistant', 'nameAr' => 'مساعد الفواتير']],
            $this->proposals->agentNames(self::TENANT, ['agent:31', 'agent:32']),
            "revoked and archived still named; another workspace's assignment is not",
        );
    }

    public function testAnAgentWhoseCredentialIsGoneHasNoName(): void
    {
        ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => 'Leave request']], 'bearer');

        self::assertSame(['name' => null, 'nameAr' => null], json_decode($this->inbox->list($this->as(self::RANA))->getBody(), true)['data'][0]['agent']);
    }

    public function testAnInvalidCallIsNeverPutToAPerson(): void
    {
        $result = ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => []], 'bearer');

        self::assertTrue($result['isError']);
        self::assertSame([], $this->proposals->listFor(self::TENANT, self::RANA));
    }

    /** WHIT-2341: the app hears at once what can't be done, and no person is asked. */
    public function testWhatWouldBeRefusedIsNeverPutToAPerson(): void
    {
        $asked = [];
        $this->toolsCall->setChecksFirst(['POST /api/forms' => static function (Request $request) use (&$asked): ?Response {
            $asked[] = $name = ((array) json_decode($request->getBody(), true))['name'] ?? null;

            return match ($name) {
                'Taken'  => Response::error('That name is taken', 409, ['code' => 'taken']),
                'Broken' => throw new \RuntimeException('the check itself failed'),
                default  => null,
            };
        }]);

        $taken = ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => 'Taken']], 'bearer');
        self::assertTrue($taken['isError']);
        self::assertSame('taken', json_decode($taken['content'][0]['text'], true)['details']['code'] ?? null);
        self::assertSame([], $this->proposals->listFor(self::TENANT, self::RANA));

        $this->ask(['name' => 'Free']);
        $this->ask(['name' => 'Broken']);
        self::assertSame(['Taken', 'Free', 'Broken'], $asked);
        self::assertCount(2, $this->proposals->listFor(self::TENANT, self::RANA), 'a check that goes wrong stops nobody');
        self::assertSame([], $this->created, 'asking ran nothing');
    }

    public function testApprovalRunsItOnceAsTheirDelegate(): void
    {
        $id = $this->ask(['name' => 'Leave request']);

        $first  = $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
        $second = $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);

        self::assertSame(200, $first->getStatusCode());
        self::assertSame([409, 'no_longer_waiting'], self::refusal($second), 'a second approval runs nothing');
        self::assertSame([['name' => 'Leave request']], $this->created);
        self::assertSame('approved', $this->stored($id, self::TENANT)['status']);
        self::assertNotNull($this->stored($id, self::TENANT)['result']);
    }

    /**
     * READINESS TM-7: a plain key's proposal runs under the key as it is at
     * approval. Revoked since it asked: nothing runs.
     */
    public function testAProposalFromAKeyRevokedSinceItAskedCanNotRun(): void
    {
        $this->pdo->prepare("INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, principal_kind, scope, expires_at)
                             VALUES ('jti-billing-assistant', ?, ?, 'Billing assistant', ?, ?, ?)")
            ->execute([self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, json_encode(['tools:call']), gmdate('Y-m-d H:i:s', time() + 86400)]);
        $inbox = new AgentProposalsApiHandler($this->proposals, $this->toolsCall, mcpTokens: new \Whity\Mcp\Auth\McpTokenService($this->pdo, new \Whity\Auth\JwtParser('agent-proposals-test-secret-32-chars!')));

        $runs = $this->ask(['name' => 'Runs while the key is live']);
        self::assertSame(200, $inbox->approve($this->as(self::RANA), ['id' => (string) $runs])->getStatusCode());

        $id = $this->ask(['name' => 'Asked before the key was revoked']);
        $scope = $this->pdo->prepare('UPDATE mcp_tokens SET scope = ? WHERE jti = ?');
        $scope->execute([json_encode(['resources:read']), 'jti-billing-assistant']);
        self::assertSame([409, 'connection_not_allowed'], self::refusal($inbox->approve($this->as(self::RANA), ['id' => (string) $id])));
        $scope->execute([json_encode(['tools:call']), 'jti-billing-assistant']);
        $this->pdo->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?)')
            ->execute(['jti-billing-assistant', gmdate('Y-m-d H:i:s', time() + 86400)]);

        $response = $inbox->approve($this->as(self::RANA), ['id' => (string) $id]);

        self::assertSame([409, 'connection_ended'], self::refusal($response), $response->getBody());
        self::assertSame([['name' => 'Runs while the key is live']], $this->created);
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status'], 'it can still be declined');
    }

    public function testApprovalCanEditTheArguments(): void
    {
        $id = $this->ask(['name' => 'Leave reqest']);

        $this->inbox->approve($this->as(self::RANA, '{"arguments":{"name":"Leave request"}}'), ['id' => (string) $id]);

        self::assertSame([['name' => 'Leave request']], $this->created);
    }

    /** WHIT-2052: the person sees that login details are sent, never what they are; the call still gets them. */
    public function testLoginDetailsAreCoveredOnTheCardAndArriveWhenApproved(): void
    {
        $channels = [
            'email'    => ['smtp_password' => 'made-up-1'],
            'sms'      => ['credentials' => ['auth_token' => 'made-up-2']],
            'whatsapp' => ['access_token' => 'made-up-3'],
            'telegram' => ['config' => ['botToken' => 'made-up-4']],
            'push'     => ['config' => '{"private_key":"made-up-5"}'],
            'webhook'  => ['signing_secret' => 'made-up-6'],
            'plugin'   => ['door' => 'made-up-7'],
        ];
        foreach ($channels as $channel => $secret) {
            $arguments = ['name' => $channel] + $secret;
            $id        = $this->ask($arguments);

            $listed = json_decode($this->inbox->list($this->as(self::RANA))->getBody(), true)['data'][0];
            self::assertStringNotContainsString('made-up', (string) json_encode($listed), $channel);
            self::assertStringContainsString('•••', (string) json_encode($listed, JSON_UNESCAPED_UNICODE), $channel);
            self::assertSame($channel, $listed['arguments']['name']);

            // Edited on the card: the covered part comes back as it was shown.
            $edited   = ['name' => $channel . ' two'] + $listed['arguments'];
            $approved = $this->inbox->approve($this->as(self::RANA, (string) json_encode(['arguments' => $edited])), ['id' => (string) $id]);
            self::assertSame(200, $approved->getStatusCode(), $approved->getBody());
            self::assertStringNotContainsString('made-up', $approved->getBody(), $channel);
            self::assertEquals(['name' => $channel . ' two'] + $secret, end($this->created), $channel);
        }
    }

    /** WHIT-2052: dots that moved could stand for another secret, so nothing runs and the request keeps waiting. */
    public function testAnEditThatMovedAHiddenValueRunsNothing(): void
    {
        $id    = $this->ask(['name' => 'Boxes', 'boxes' => [['name' => 'One', 'password' => 'made-up-1'], ['name' => 'Two', 'password' => 'made-up-2']]]);
        $shown = json_decode($this->inbox->list($this->as(self::RANA))->getBody(), true)['data'][0]['arguments'];

        foreach ([['boxes' => [$shown['boxes'][1]]], ['boxes' => array_reverse($shown['boxes'])], ['name' => '•••']] as $change) {
            $answer = $this->inbox->approve($this->as(self::RANA, (string) json_encode(['arguments' => $change + $shown])), ['id' => (string) $id]);
            self::assertSame(422, $answer->getStatusCode());
            self::assertStringContainsString('Nothing ran', $answer->getBody());
        }
        self::assertSame([], $this->created);
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status']);
    }

    /** WHIT-2052: an operation may repeat the password it refused; what is kept and shown doesn't. */
    public function testAnErrorThatRepeatsASecretIsKeptWithoutIt(): void
    {
        $id     = $this->ask(['name' => 'Refused', 'password' => 'made-up"1']);
        $answer = $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);

        self::assertSame('made-up"1', $this->created[0]['password'], 'the call itself gets it');
        $kept = $this->stored($id, self::TENANT)['result'];
        self::assertTrue($kept['isError']);
        foreach ([$answer->getBody(), (string) json_encode($kept)] as $text) {
            self::assertStringNotContainsString('made-up', $text);
            self::assertStringContainsString('refused', $text);
        }
    }

    /** WHIT-2052: the title of a request, and the email about it, say the operation and never what is sent. */
    public function testTheSummaryAndTheEmailCarryNoValue(): void
    {
        $this->pdo->exec('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (' . self::RANA . ", 'rana@example.test', true, true, CURRENT_TIMESTAMP)");
        $id = $this->ask(['name' => 'made-up-name', 'password' => 'made-up-1', 'door' => 'made-up-2']);
        self::assertSame('Create a form', $this->stored($id, self::TENANT)['summary']);

        /** @var \ArrayObject<int, string> $mails */
        $mails  = new \ArrayObject();
        $mailer = new class ($mails) implements \Whity\Core\Mail\Mailer {
            /** @param \ArrayObject<int, string> $mails */
            public function __construct(private readonly \ArrayObject $mails)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->mails->append($subject . $textBody . $htmlBody);
            }
        };
        $settings = new \Whity\Core\Settings\SettingsService(new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo), new \Whity\Core\Settings\TenantSettingsRepository($this->pdo));
        $notifier = new \Whity\Core\Notification\AgentEmailNotifier(
            $this->pdo,
            $this->proposals,
            new \Whity\Core\Identity\ProfileEmailRepository($this->pdo),
            new \Whity\Core\Store\ArraySharedStore(),
            new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $settings),
            'https://app.example.test/admin/approvals',
        );
        self::assertTrue($notifier->proposalCreated(['tenant_id' => self::TENANT, 'proposal_id' => $id, 'on_behalf_of_profile_id' => self::RANA]));
        self::assertCount(1, $mails);
        self::assertStringContainsString('Create a form', (string) $mails[0]);
        self::assertStringNotContainsString('made-up', (string) $mails[0]);
    }

    public function testDecliningRunsNothing(): void
    {
        $id = $this->ask(['name' => 'Leave request']);

        self::assertSame(200, $this->inbox->decline($this->as(self::RANA), ['id' => (string) $id])->getStatusCode());
        self::assertSame([409, 'no_longer_waiting'], self::refusal($this->inbox->approve($this->as(self::RANA), ['id' => (string) $id])));
        self::assertSame([], $this->created);
    }

    public function testADeclineJustMadeCanBeUndoneByThePersonWhoMadeIt(): void
    {
        $id     = $this->ask(['name' => 'Leave request']);
        $params = ['id' => (string) $id];

        self::assertSame([409, 'decline_is_final'], self::refusal($this->inbox->takeBack($this->as(self::RANA), $params)), 'nothing was declined yet');
        $this->inbox->decline($this->as(self::RANA, '{"reason":"Not now"}'), $params);
        self::assertSame(404, $this->inbox->takeBack($this->as(self::OMAR), $params)->getStatusCode(), 'someone else\'s');

        $back = $this->inbox->takeBack($this->as(self::RANA), $params);
        self::assertSame(200, $back->getStatusCode());
        $shown = json_decode($back->getBody(), true)['data'];
        self::assertSame(['waiting', null, null], [$shown['status'], $shown['decidedAt'], $shown['declineReason']]);
        self::assertSame([], $this->created, 'nothing ran');
        self::assertSame(200, $this->inbox->approve($this->as(self::RANA), $params)->getStatusCode(), 'it can be decided again');
        self::assertSame([409, 'decline_is_final'], self::refusal($this->inbox->takeBack($this->as(self::RANA), $params)), 'an approval is not a decline');
    }

    public function testAnOldDeclineStaysDeclined(): void
    {
        $id = $this->ask(['name' => 'Leave request']);
        $this->inbox->decline($this->as(self::RANA), ['id' => (string) $id]);
        $this->pdo->exec("UPDATE agent_proposals SET decided_at = '2000-01-01 00:00:00' WHERE id = {$id}");

        self::assertSame([409, 'decline_is_final'], self::refusal($this->inbox->takeBack($this->as(self::RANA), ['id' => (string) $id])));
        self::assertSame('declined', $this->stored($id, self::TENANT)['status']);
    }

    public function testOnlyTheGrantingPersonDecides(): void
    {
        $id = $this->ask(['name' => 'Leave request']);

        self::assertSame(404, $this->inbox->approve($this->as(self::OMAR), ['id' => (string) $id])->getStatusCode());
        self::assertSame(404, $this->inbox->decline($this->as(self::OMAR), ['id' => (string) $id])->getStatusCode());
        self::assertSame([], json_decode($this->inbox->list($this->as(self::OMAR))->getBody(), true)['data']);
        self::assertSame([], $this->created);
    }

    public function testAnExpiredProposalCanNotBeApproved(): void
    {
        $id = $this->ask(['name' => 'Leave request']);
        $this->pdo->exec("UPDATE agent_proposals SET expires_at = '2000-01-01 00:00:00' WHERE id = {$id}");

        self::assertSame([409, 'no_longer_waiting'], self::refusal($this->inbox->approve($this->as(self::RANA), ['id' => (string) $id])));
        self::assertSame('expired', json_decode($this->inbox->list($this->as(self::RANA))->getBody(), true)['data'][0]['status']);
        self::assertSame([], $this->created);
    }

    public function testApprovalChecksAgainAndRecordsARefusal(): void
    {
        $id = $this->ask(['name' => 'Leave request']);
        $this->ranaMayManageForms = false;

        self::assertSame(200, $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id])->getStatusCode());
        self::assertSame([], $this->created, 'the person no longer may, so nothing ran');
        self::assertTrue($this->stored($id, self::TENANT)['result']['isError']);
    }

    /**
     * WHIT-1042 (TplImpactPlan): a Whity Builder publish whose tests failed
     * can't be approved, alone or together; the person declines it with the
     * failing tests named, and that reason is kept for the agent.
     */
    public function testAnImpactPlanWithFailedTestsCanNotBeApproved(): void
    {
        $id = $this->plan(['level' => 'safe', 'changes' => [], 'tests' => ['passed' => 23, 'failed' => 1]]);

        $refused = $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('tests_failed', $refused->getBody());
        $bulk = json_decode($this->inbox->bulkApprove($this->as(self::RANA, (string) json_encode(['ids' => [$id]])))->getBody(), true)['data'];
        self::assertSame([['id' => $id, 'reason' => 'open_on_its_own']], $bulk['refused']);
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status']);

        $declined = $this->inbox->decline($this->as(self::RANA, '{"reason":"Fix the failing test: Orders with no notes keep an empty pickup time."}'), ['id' => (string) $id]);
        self::assertSame(200, $declined->getStatusCode());
        self::assertSame('Fix the failing test: Orders with no notes keep an empty pickup time.', json_decode($declined->getBody(), true)['data']['declineReason']);
        self::assertSame('declined', $this->stored($id, self::TENANT)['status']);
    }

    public function testADestructiveImpactPlanNeedsTheTick(): void
    {
        $id = $this->plan(['level' => 'destructive', 'changes' => [], 'tests' => ['passed' => 24, 'failed' => 0]]);

        $refused = $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('acknowledge_destructive', $refused->getBody());
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status']);

        self::assertSame(200, $this->inbox->approve($this->as(self::RANA, '{"acknowledgedDestructive":true}'), ['id' => (string) $id])->getStatusCode());
        self::assertSame('approved', $this->stored($id, self::TENANT)['status']);
    }

    /** WHIT-2055: approving issues or sends the draft as it was when the app asked. */
    public function testADraftNobodyChangedIsIssuedAndThenSent(): void
    {
        $this->useDrafts();
        $invoice = $this->invoiceDraft();
        $issue   = $this->askFor('/api/accounting/invoices/{id:\d+}/issue', $invoice);
        $send    = $this->askFor('/api/accounting/invoices/{id:\d+}/send', $invoice);
        $quote   = $this->askFor('/api/sales/quotes/{id:\d+}/send', $this->quoteDraft());

        self::assertSame($issue, $this->askFor('/api/accounting/invoices/{id:\d+}/issue', $invoice), 'the same draft asked again is the same card');
        foreach ([$issue, $send, $quote] as $id) {
            $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
            self::assertFalse($this->stored($id, self::TENANT)['result']['isError'] ?? false, 'issuing changes nothing the invoice says, so sending it still runs');
        }
        self::assertSame(["issue {$invoice}", "send {$invoice}", 'quote'], $this->handedOver);
        self::assertSame('issued', $this->invoices->get(self::TENANT, $invoice)['status']);
    }

    /** WHIT-2055 */
    public function testADraftChangedSinceTheAppAskedIsNotIssuedOrSent(): void
    {
        $this->useDrafts();
        $line    = ['description' => 'Birthday cake', 'quantity' => '1', 'unit_price_minor' => 9000, 'tax_category' => 'exempt', 'account_code' => '4200'];
        $issue   = '/api/accounting/invoices/{id:\d+}/issue';
        $changes = [['notes' => 'Deliver on Sunday'], ['lines' => [$line]], ['due_date' => '2027-01-31']];
        foreach ($changes as $change) {
            $invoice = $this->invoiceDraft();
            $asked   = $this->askFor($issue, $invoice);
            $this->invoices->update(self::TENANT, $invoice, $change);

            $this->inbox->approve($this->as(self::RANA), ['id' => (string) $asked]);
            $result = $this->stored($asked, self::TENANT)['result'];
            self::assertTrue($result['isError']);
            self::assertStringContainsString('changed after this was asked for', $result['content'][0]['text']);
            self::assertSame('draft', $this->invoices->get(self::TENANT, $invoice)['status']);
        }

        $quote = $this->quoteDraft();
        $asked = $this->askFor('/api/sales/quotes/{id:\d+}/send', $quote);
        $this->quotes->update(self::TENANT, $quote, ['terms' => 'Half now, half on delivery']);
        $again = $this->askFor('/api/sales/quotes/{id:\d+}/send', $quote);
        self::assertNotSame($asked, $again, 'the changed draft is a new card');
        $this->inbox->approve($this->as(self::RANA), ['id' => (string) $asked]);
        self::assertSame([], $this->handedOver);

        $this->inbox->approve($this->as(self::RANA), ['id' => (string) $again]);
        self::assertSame(['quote'], $this->handedOver, 'asked again as it is now, it goes out');
    }

    /** WHIT-2055 and WHIT-1986 through one handler, wired as public/index.php does: neither check hides the other. */
    public function testAChangedDraftAndAChangedRecordAreBothRefused(): void
    {
        $wiring = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        foreach ([
            '$draftVersion = (new \Whity\Core\Agent\DraftVersions($accountingInvoices->get(...), $salesQuotes->get(...)))->for(...);',
            '$recordVersion = $dataTypesHandler->versionForCall(...);',
            '$mcpToolsCallHandler->setRecordVersion(static fn (string $path, array $arguments, int $tenantId): ?string => $draftVersion($path, $arguments, $tenantId) ?? $recordVersion($path, $arguments, $tenantId));',
        ] as $line) {
            self::assertStringContainsString($line, $wiring, 'useDrafts() wires the handler the same way');
        }

        $this->useDrafts();
        $this->pdo->exec("INSERT INTO acme_notes (id, tenant_id, title, status) VALUES (5, 1, 'Closed on Friday', 'active'), (6, 1, 'Open on Sunday', 'active')");
        $status = function (): array {
            $read = $this->pdo->prepare('SELECT status FROM acme_notes ORDER BY id');
            $read->execute();

            return $read->fetchAll(PDO::FETCH_COLUMN);
        };
        $send   = '/api/accounting/invoices/{id:\d+}/send';
        $trash  = '/api/data-types/{type}/{id}/trash';
        [$invoice, $sameInvoice] = [$this->invoiceDraft(), $this->invoiceDraft()];
        $changed = [$this->askFor($send, $invoice), $this->askFor($trash, 5, ['type' => 'acme:note', 'id' => '5'])];
        $same    = [$this->askFor($send, $sameInvoice), $this->askFor($trash, 6, ['type' => 'acme:note', 'id' => '6'])];

        $this->invoices->update(self::TENANT, $invoice, ['notes' => 'Deliver on Sunday']);
        $this->pdo->exec("UPDATE acme_notes SET title = 'Open on Friday after all' WHERE id = 5");

        foreach ($changed as $id) {
            $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
            $result = $this->stored($id, self::TENANT)['result'];
            self::assertTrue($result['isError']);
            self::assertStringContainsString('changed after this was asked for', $result['content'][0]['text']);
        }
        self::assertSame([], $this->handedOver);
        self::assertSame(['active', 'active'], $status());

        foreach ($same as $id) {
            $this->inbox->approve($this->as(self::RANA), ['id' => (string) $id]);
        }
        self::assertSame(["send {$sameInvoice}"], $this->handedOver, 'what nobody touched goes on as before');
        self::assertSame(['active', 'trashed'], $status());
    }

    /** WHIT-2055: the address is in the call that was approved; the customer's own may change meanwhile. */
    public function testAnInvoiceGoesToTheAddressThatWasApproved(): void
    {
        $this->useDrafts();
        $this->pdo->exec("UPDATE contacts SET email = 'orders@example.test' WHERE id = 41");
        $invoice = $this->invoiceDraft();
        $asked   = $this->askFor('/api/accounting/invoices/{id:\d+}/send', $invoice, ['to' => 'orders@example.test']);
        self::assertSame('orders@example.test', $this->stored($asked, self::TENANT)['arguments']['to'] ?? null);

        $this->pdo->exec("UPDATE contacts SET email = 'someone@example.test' WHERE id = 41");
        $this->inbox->approve($this->as(self::RANA), ['id' => (string) $asked]);
        self::assertSame(["send {$invoice} to orders@example.test"], $this->handedOver);
    }

    /** WHIT-2055 */
    public function testInAListOnlyTheChangedDraftIsLeft(): void
    {
        $this->useDrafts();
        [$first, $second, $third] = [$this->invoiceDraft(), $this->invoiceDraft(), $this->invoiceDraft()];
        $asked = $this->toolsCall->askForList($this->agent(), $this->toolFor('/api/accounting/invoices/{id:\d+}/issue'), [['id' => $first], ['id' => $second], ['id' => $third]], new ToolSurfaceRequest());
        $id    = (int) json_decode($asked['content'][0]['text'], true)['proposal']['id'];
        $this->invoices->update(self::TENANT, $second, ['notes' => 'Deliver on Sunday']);

        $done = json_decode($this->inbox->approve($this->as(self::RANA, '{"items":[1,2,3]}'), ['id' => (string) $id])->getBody(), true)['data'];
        self::assertSame(['done', 'refused', 'done'], array_column($done['items'], 'status'));
        self::assertSame(["issue {$first}", "issue {$third}"], $this->handedOver);
    }

    /** WHIT-2055 */
    public function testOnlyAnOperationThatHandsOverADraftHereHasItsVersion(): void
    {
        $this->useDrafts();
        $invoice  = $this->invoiceDraft();
        $versions = new DraftVersions($this->invoices->get(...), $this->quotes->get(...));

        self::assertNotNull($versions->for('/api/v1/accounting/invoices/{id:\d+}/issue', ['id' => (string) $invoice], self::TENANT));
        self::assertNull($versions->for('/api/accounting/invoices/{id:\d+}/issue', ['id' => $invoice], 2), 'another workspace has no such invoice');
        self::assertNull($versions->for('/api/accounting/invoices/{id:\d+}', ['id' => $invoice], self::TENANT), 'a change to the draft carries its own content');
        self::assertNull($versions->for('/api/accounting/invoices/{id:\d+}/issue', [], self::TENANT));
    }

    public function testADeclineWithoutAReasonKeepsNone(): void
    {
        $id = $this->ask(['name' => 'Leave request']);

        $declined = $this->inbox->decline($this->as(self::RANA, '{"reason":"   "}'), ['id' => (string) $id]);

        self::assertNull(json_decode($declined->getBody(), true)['data']['declineReason']);
    }

    public function testAgentsCanNotReachTheApprovalRoutes(): void
    {
        ToolDeriver::clearCache();
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $m): null => null);
        $names   = array_column($deriver->deriveTools(), 'name');

        foreach (['get_api_me_agent_proposals', 'post_api_me_agent_proposals_id_approve', 'post_api_me_agent_proposals_id_decline', 'post_api_me_agent_proposals_id_identity_check'] as $name) {
            self::assertContains($name, $names);
            self::assertFalse($deriver->isExposed($name), "{$name} must not be on the MCP surface");
        }
    }

    public function testANeedsVerifyingProposalRunsOnlyOnceThePersonConfirmsItsThem(): void
    {
        $id    = $this->needsVerifying(['name' => 'Roles review']);
        $inbox = $this->gatedInbox();

        foreach (['', '{"code":""}', '{"code":"000000"}'] as $body) {
            $res = $inbox->approve($this->as(self::RANA, $body), ['id' => (string) $id]);
            self::assertSame(403, $res->getStatusCode());
            self::assertStringContainsString('identity_check_failed', $res->getBody());
        }
        self::assertSame([], $this->created, 'nothing runs before the check');
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status']);

        $res = $inbox->approve($this->as(self::RANA, '{"code":"' . self::GOOD_CODE . '"}'), ['id' => (string) $id]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame([['name' => 'Roles review']], $this->created);
    }

    public function testWithoutTheCheckANeedsVerifyingProposalNeverRuns(): void
    {
        $id = $this->needsVerifying(['name' => 'Roles review']);

        $res = $this->inbox->approve($this->as(self::RANA, '{"code":"' . self::GOOD_CODE . '"}'), ['id' => (string) $id]);

        self::assertSame(503, $res->getStatusCode());
        self::assertSame([], $this->created);
        self::assertSame('waiting', $this->stored($id, self::TENANT)['status']);
    }

    public function testBulkApprovalNeverRunsANeedsVerifyingProposal(): void
    {
        $id = $this->needsVerifying(['name' => 'Roles review']);

        $res  = $this->gatedInbox()->bulkApprove($this->as(self::RANA, '{"ids":[' . $id . '],"code":"' . self::GOOD_CODE . '"}'));
        $data = json_decode($res->getBody(), true)['data'];

        self::assertSame([], $data['approved']);
        self::assertSame([['id' => $id, 'reason' => 'open_on_its_own']], $data['refused']);
        self::assertSame([], $this->created);
    }

    public function testOnlyANeedsVerifyingProposalStartsACheck(): void
    {
        $ordinary = $this->ask(['name' => 'Leave request']);
        $gated    = $this->needsVerifying(['name' => 'Roles review']);
        $inbox    = $this->gatedInbox();

        self::assertSame(422, $inbox->identityCheck($this->as(self::RANA), ['id' => (string) $ordinary])->getStatusCode());
        self::assertSame(404, $inbox->identityCheck($this->as(self::OMAR), ['id' => (string) $gated])->getStatusCode(), 'only the person it acts for');
    }

    public function testACodeForAnotherProposalDoesNotApproveThisOne(): void
    {
        $id = $this->needsVerifying(['name' => 'Roles review']);
        $this->goodPurpose = GatedApproval::purpose(GatedApproval::AGENT_PROPOSAL, (string) ($id + 1));

        $res = $this->gatedInbox()->approve($this->as(self::RANA, '{"code":"' . self::GOOD_CODE . '"}'), ['id' => (string) $id]);

        self::assertSame(403, $res->getStatusCode());
        self::assertSame([], $this->created);
    }

    /**
     * A proposal that changes who can do what: Needs verifying (tier 3).
     *
     * @param array<string, mixed> $arguments
     */
    private function needsVerifying(array $arguments): int
    {
        return $this->proposals->create(
            self::TENANT,
            'jti-billing-assistant',
            self::RANA,
            'post_api_forms',
            $arguments,
            ['tools:call'],
            ['roles:manage'],
            'Change who can review forms',
        );
    }

    /** The inbox with the gate; a fixed code stands in for the person's check. */
    private function gatedInbox(): AgentProposalsApiHandler
    {
        $test = $this;
        $identity = new class ($this->pdo, $test) extends IdentityCheck {
            public function __construct(PDO $pdo, private readonly AgentProposalsRealEngineTest $test)
            {
                parent::__construct($pdo, new SigningChallengeRepository($pdo));
            }

            public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
            {
                return $code === AgentProposalsRealEngineTest::GOOD_CODE && $this->test->purposeIsGood($purpose) ? self::TOTP : null;
            }
        };

        return new AgentProposalsApiHandler($this->proposals, $this->toolsCall, gate: new GatedApproval($identity));
    }

    /** @internal for the stand-in check */
    public function purposeIsGood(string $purpose): bool
    {
        return $this->goodPurpose === null
            ? str_starts_with($purpose, GatedApproval::AGENT_PROPOSAL . ':')
            : $purpose === $this->goodPurpose;
    }

    /** The inbox over real invoices and quotes; sending is written down instead of emailed. */
    private function useDrafts(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Northwind', 'northwind')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer) VALUES (41, 1, 'Sunrise', true)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $db        = new AccountingDb($this->pdo);
        $books     = new AccountingWorkspace($db, static fn (int $t): string => 'USD');
        $stock     = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($stock);
        $units     = new UnitCatalog($stock, $workspace);
        $items     = new ItemService($stock, $workspace, $units, static fn (int $t): string => 'USD');
        $sequences = new SequenceCounters($this->pdo);
        $today     = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-01');
        $settings  = static fn (int $t): array => [];
        $ledger    = new Ledger($db, $books, new Periods($db, $books), $sequences);
        $this->invoices = new Invoices($db, $books, $ledger, new Taxes($db, $books), $items, $units, $sequences, $settings, null, static fn () => null, $today);
        $this->quotes   = new Quotes($stock, $workspace, $items, $units, $sequences, new QuoteConversions(), $settings, static fn (int $t): string => 'USD', null, null, $today);

        $router       = new Router('');
        $declarations = [];
        $routes       = [
            '/api/accounting/invoices/{id:\d+}/issue' => function (int $id, mixed $to): void {
                $this->invoices->issue(self::TENANT, $id, self::RANA);
                $this->handedOver[] = "issue {$id}";
            },
            '/api/accounting/invoices/{id:\d+}/send'  => function (int $id, mixed $to): void {
                $this->handedOver[] = "send {$id}" . (is_string($to) ? " to {$to}" : '');
            },
            '/api/sales/quotes/{id:\d+}/send'         => function (int $id, mixed $to): void {
                $this->handedOver[] = 'quote';
            },
        ];
        foreach ($routes as $path => $run) {
            $router->registerUnversioned('POST', $path, static function (Request $request, array $params) use ($run): Response {
                $run((int) $params['id'], JsonBody::parsed($request)['to'] ?? null);

                return Response::json(['ok' => true]);
            }, null, null, 'invoices:write');
            $declarations[] = ['method' => 'POST', 'path' => $path, 'requiredPermission' => 'invoices:write', 'schema' => ['summary' => 'Hand over a draft', 'tags' => ['invoices']]];
        }
        $dataTypes = $this->noteType();
        $router->registerUnversioned('POST', '/api/data-types/{type}/{id}/trash', [$dataTypes, 'trash']);
        $declarations[] = ['method' => 'POST', 'path' => '/api/data-types/{type}/{id}/trash', 'requiredPermission' => 'invoices:write', 'schema' => ['summary' => 'Move a record to the trash', 'tags' => ['data-types']]];
        ToolDeriver::clearCache();
        $this->deriver = new ToolDeriver($declarations, [], $router, static fn (string $m): null => null);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn($this->agent());
        $this->toolsCall = new ToolsCallHandler($this->deriver, $router, $roles, $tokens, proposals: $this->proposals);
        $draftVersion  = (new DraftVersions($this->invoices->get(...), $this->quotes->get(...)))->for(...);
        $recordVersion = $dataTypes->versionForCall(...);
        $this->toolsCall->setRecordVersion(static fn (string $path, array $arguments, int $tenantId): ?string => $draftVersion($path, $arguments, $tenantId) ?? $recordVersion($path, $arguments, $tenantId));
        $this->inbox = new AgentProposalsApiHandler($this->proposals, $this->toolsCall);
    }

    /** A kind of record that core's own addresses change. */
    private function noteType(): DataTypesApiHandler
    {
        $this->pdo->exec('CREATE TABLE acme_notes (id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT, status TEXT)');
        $tables = new TableOwnershipRegistry();
        $tables->register('Acme', ['acme_notes' => TableOwnershipRegistry::SCOPE_TENANT]);
        $types = new DataTypeRegistry($tables);
        $types->register('Acme', ['note' => [
            'table'         => 'acme_notes',
            'key'           => 'id',
            'tenant_column' => 'tenant_id',
            'label'         => ['en' => 'Note'],
            'lifecycle'     => ['column' => 'status', 'states' => ['active', 'trashed'], 'default_state' => 'active', 'trashable' => true],
            'permissions'   => ['read' => 'acme:read', 'trash' => 'acme:edit'],
        ]]);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $lifecycle = new DataTypeLifecycleService($this->pdo, $types);

        return new DataTypesApiHandler(
            $types,
            $lifecycle,
            new GatedDataTypeLifecycle($types, $lifecycle, $roles),
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
        );
    }

    private function agent(): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-billing-assistant');
    }

    private function toolFor(string $path): string
    {
        $tool = $this->deriver->toolNameForRoute('POST', $path);
        self::assertIsString($tool);

        return $tool;
    }

    /** @param array<string, mixed> $more */
    private function askFor(string $path, int $id, array $more = []): int
    {
        $result = ($this->toolsCall)(['name' => $this->toolFor($path), 'arguments' => $more + ['id' => $id]], 'bearer');

        return (int) json_decode($result['content'][0]['text'], true)['proposal']['id'];
    }

    private function invoiceDraft(): int
    {
        return (int) $this->invoices->create(self::TENANT, self::RANA, ['contact_id' => 41, 'lines' => [
            ['description' => 'Birthday cake', 'quantity' => '1', 'unit_price_minor' => 4500, 'tax_category' => 'exempt', 'account_code' => '4200'],
        ]])['invoice']['id'];
    }

    private function quoteDraft(): int
    {
        return (int) $this->quotes->create(self::TENANT, self::RANA, ['contact_id' => 41, 'lines' => [
            ['description' => 'Birthday cake', 'quantity' => '1', 'price_minor' => 4500],
        ]])['quote']['id'];
    }

    /** @return array<string, mixed> */
    private function stored(int $id, int $tenantId): array
    {
        $proposal = $this->proposals->find($id, $tenantId);
        self::assertIsArray($proposal);
        return $proposal;
    }

    /** @param array<string, mixed> $arguments */
    private function ask(array $arguments): int
    {
        $result = ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => $arguments], 'bearer');
        return (int) json_decode($result['content'][0]['text'], true)['proposal']['id'];
    }

    /**
     * A Whity Builder publish proposal with this impact plan, as the agent's
     * call would file it.
     *
     * @param array<string, mixed> $diff
     */
    private function plan(array $diff): int
    {
        return $this->proposals->create(
            self::TENANT,
            'jti-whity-builder',
            self::RANA,
            WorkspacePluginProposalDiffs::PUBLISH,
            ['manifest' => ['plugin' => ['name' => 'CakeOrders']]],
            ['tools:call'],
            ['plugins:publish'],
            'Publish a workspace plugin',
            diff: $diff,
        );
    }

    private function as(int $profileId, string $body = ''): Request
    {
        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], $body);
        $request->user = (object) ['profile_id' => $profileId];
        return $request;
    }

    /**
     * Its status and the fixed code a screen words in the reader's language.
     *
     * @return array{int, ?string}
     */
    private static function refusal(\Whity\Core\Response $answer): array
    {
        return [$answer->getStatusCode(), json_decode($answer->getBody(), true)['details']['code'] ?? null];
    }
}
