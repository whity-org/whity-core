<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use Database\Migrations\AddAskBeforeChanges;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Api\AiPrincipalsApiHandler;
use Whity\Api\ConnectedAppsApiHandler;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\ProposalTier;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Sdk\Http\PrivateAnswer;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Taskaat\TaskRulesSetBy;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatConnection;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\Middleware\PaymentWall;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpTokenHandler;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * WHIT-1892: an AI app connected in a person's name asks before it changes
 * anything, unless that person chose otherwise; a workspace may require it. The
 * person approves signed in to Whity, never through an app, and an approved call
 * runs once, with the rights they have at that moment.
 */
final class AskBeforeChangesRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;
    private const SECRET = 'ask-first-test-secret-padded-to-32-chars-min';

    private PDO $pdo;
    private AskFirst $askFirst;
    private ConnectedApps $apps;
    private McpTokenService $keys;
    private AgentProposalRepository $proposals;
    private ToolsCallHandler $toolsCall;
    private ToolsListHandler $toolsList;
    private DiscoveryTools $discovery;
    private AgentProposalsApiHandler $inbox;
    private ConnectedAppsApiHandler $appsApi;
    private McpTokenHandler $keysApi;
    private McpPrincipal $caller;
    private SubscriptionService $subscriptions;
    private bool $mayManageForms = true;

    /** @var list<string> what really ran */
    private array $ran = [];
    /** Whether the last form was made by an agent. */
    private ?bool $byAgent = null;

    private ?string $errorLog = null;

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        unset($_COOKIE['access_token']);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, 1, 1, 'active', CURRENT_TIMESTAMP)")->execute([$id]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $router = new Router('');
        $router->registerUnversioned('GET', '/api/forms', function (): Response {
            $this->ran[] = 'read';
            return Response::json(['data' => []]);
        }, null, null, 'forms:read');
        $router->registerUnversioned('POST', '/api/forms', function (Request $request): Response {
            $this->byAgent = $request->isAgent();
            $this->ran[]   = 'form ' . (json_decode($request->getBody(), true)['name'] ?? '');
            return Response::json(['id' => count($this->ran)], 201);
        }, null, null, 'forms:manage');
        $router->registerUnversioned('DELETE', '/api/forms/{id:\d+}', fn (): Response => Response::json([]), null, null, 'forms:manage');
        $router->registerUnversioned('POST', '/api/records/{id:\d+}', function (): Response {
            $this->ran[] = 'record';
            return Response::json([]);
        });
        $router->registerUnversioned('POST', '/api/keys', function (): Response {
            $this->ran[] = 'key';
            return PrivateAnswer::mark(Response::json(['key' => 'a-secret']));
        }, null, null, 'forms:manage');
        $deriver = new ToolDeriver([
            ['method' => 'POST', 'path' => '/api/keys', 'requiredPermission' => 'forms:manage', 'schema' => [
                'summary' => 'Make a key', 'tags' => ['forms'], 'mcp' => ['answersPrivately' => true],
                'request' => ['type' => 'object', 'properties' => ['for' => ['type' => 'string']]],
            ]],
            // No permission of its own: the arguments decide it.
            ['method' => 'POST', 'path' => '/api/records/{id:\d+}', 'schema' => [
                'summary' => 'Act on a record', 'tags' => ['forms'], 'mcp' => true,
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'request' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string'], 'of' => ['type' => 'string']]],
            ]],
            ['method' => 'GET', 'path' => '/api/forms', 'requiredPermission' => 'forms:read', 'schema' => ['summary' => 'List forms', 'tags' => ['forms']]],
            ['method' => 'POST', 'path' => '/api/forms', 'requiredPermission' => 'forms:manage', 'schema' => [
                'summary' => 'Create a form', 'tags' => ['forms'],
                'request' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                'mcp' => ['undo' => ['windowSeconds' => 1800, 'operation' => 'delete_api_forms_id', 'arguments' => ['id' => '/result/id']]],
            ]],
            ['method' => 'DELETE', 'path' => '/api/forms/{id:\d+}', 'requiredPermission' => 'forms:manage', 'schema' => [
                'summary' => 'Delete a form', 'tags' => ['forms'],
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            ]],
        ], [], $router, static fn (string $m): null => null);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayManageForms);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);

        $authored        = $this->pluginTools();
        $jwt             = new JwtParser(self::SECRET);
        $this->askFirst  = new AskFirst($this->pdo);
        $this->apps      = new ConnectedApps($this->pdo);
        $this->keys      = new McpTokenService($this->pdo, $jwt);
        $this->proposals = new AgentProposalRepository($this->pdo);
        $actions         = new AgentActionRepository($this->pdo);
        $this->toolsList = new ToolsListHandler($deriver, $roles, $tokens, $authored, $this->askFirst);
        $this->toolsCall = new ToolsCallHandler(
            $deriver,
            $router,
            $roles,
            $tokens,
            authoredTools: $authored,
            proposals: $this->proposals,
            actions: $actions,
            callKeys: new McpCallKeys($this->pdo),
            connectedApps: $this->apps,
            approvalsUrl: 'https://whity.example/admin/approvals',
            askFirst: $this->askFirst,
        );
        $this->toolsCall->setArgumentPermission(static fn (string $method, string $path, array $arguments): ?string => str_starts_with($path, '/api/records/') ? 'records:' . ($arguments['action'] ?? 'read') : null);
        // A plugin's records, changed through core's own tools (WHIT-1968).
        $this->toolsCall->setRecordPlugin(static fn (string $path, array $arguments): ?string => str_starts_with($path, '/api/records/') ? ($arguments['of'] ?? null) : null);
        $this->subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)));
        $this->toolsCall->setPaymentWall(new PaymentWall($this->subscriptions));
        $this->discovery = new DiscoveryTools($this->toolsList, $this->toolsCall, $tokens, proposals: $this->proposals);
        $this->inbox     = new AgentProposalsApiHandler(
            $this->proposals,
            $this->toolsCall,
            actions: $actions,
            mcpTokens: $this->keys,
            connectedApps: $this->apps,
            membership: new ActiveTenantMembershipGuard($this->pdo),
        );
        $this->appsApi = new ConnectedAppsApiHandler($this->apps, $roles, $this->askFirst);
        $this->keysApi = new McpTokenHandler(new TokenValidator($jwt, $this->pdo), $this->keys, askFirst: $this->askFirst);
        $this->caller  = $this->signedInApp('claude');
    }

    protected function tearDown(): void
    {
        if ($this->errorLog !== null) {
            ini_set('error_log', $this->errorLog);
        }
        ToolDeriver::clearCache();
        TenantContext::reset();
        unset($_COOKIE['access_token']);
    }

    // A new connection asks.

    public function testAnAppThatJustSignedInAsksAndIsToldToWait(): void
    {
        $result   = $this->createForm('Orders');
        $answer   = json_decode($result['content'][0]['text'], true);
        $proposal = $answer['proposal'];

        self::assertSame([], $this->ran, 'nothing changed');
        self::assertSame('waiting', $proposal['status']);
        self::assertStringContainsString('Not done yet', $answer['message']);
        self::assertStringContainsString('https://whity.example/admin/approvals', $answer['message']);
        self::assertStringContainsString('do not call it again', $answer['message']);

        $approved = $this->approve($proposal['id']);
        self::assertSame(200, $approved->getStatusCode());
        self::assertSame(['form Orders'], $this->ran);
        self::assertFalse($this->byAgent, 'it ran as the person’s own app, as when it did not ask');
        self::assertSame(1, $this->rows('agent_actions'), 'the person can undo it');
    }

    public function testAKeyMadeInTheWizardAsksUnlessThePersonChoseOtherwise(): void
    {
        $asks = $this->makeKey([]);
        self::assertTrue($asks['asks_first']);
        $this->caller = $this->keyOwner($asks['jti']);
        $id           = $this->askedFor('Orders');
        self::assertSame([], $this->ran);
        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame(['form Orders'], $this->ran);

        $free = $this->makeKey(['asksFirst' => false]);
        self::assertFalse($free['asks_first']);
        $this->caller = $this->keyOwner($free['jti']);
        $this->createForm('Menu');
        self::assertSame(['form Orders', 'form Menu'], $this->ran);
    }

    public function testReadingNeverAsks(): void
    {
        $this->askFirst->require(self::TENANT, true);
        ($this->toolsCall)(['name' => 'get_api_forms', 'arguments' => []], 'bearer');

        self::assertSame(['read'], $this->ran);
        self::assertSame([], $this->waiting());
    }

    /** WHIT-2168: what search says matches what the call then does. */
    public function testSearchSaysBeforehandWhatWaits(): void
    {
        $says = function (): array {
            $out = [];
            foreach (['get_api_forms', 'post_api_forms', 'exams_grade', 'exams_rename'] as $name) {
                $one        = json_decode($this->discovery->call(['name' => 'search_operations', 'arguments' => ['operationId' => $name]], 'bearer')['content'][0]['text'], true);
                $out[$name] = [$one['needsApproval'], $one['agentPolicy']];
            }
            return $out;
        };
        $waits = [true, 'propose'];
        $runs  = [false, 'allow'];

        self::assertSame(['get_api_forms' => $runs, 'post_api_forms' => $waits, 'exams_grade' => $waits, 'exams_rename' => $waits], $says());
        $this->setApp(false);
        self::assertSame(['get_api_forms' => $runs, 'post_api_forms' => $runs, 'exams_grade' => $waits, 'exams_rename' => $runs], $says(), 'an area that always waits still says so');
    }

    public function testABrowserSessionIsThePersonAndDoesNotAsk(): void
    {
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'session', ['tools:call'], 'session');
        $this->createForm('Orders');

        self::assertSame(['form Orders'], $this->ran);
    }

    public function testAConnectionWithNoRowOrWrittenWithoutTheChoiceAsks(): void
    {
        self::assertTrue($this->askFirst->asks($this->keyOwner('unknown')));

        $this->pdo->prepare("INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind, first_used_at, last_used_at)
                             VALUES (1, 101, ?, 'Forgot', 'oauth', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")
            ->execute([ConnectedApps::keyOf($this->principal('forgot'))]);
        self::assertTrue($this->askFirst->asks($this->principal('forgot')));

        $this->oldKey('forgot-key');
        self::assertTrue($this->askFirst->asks($this->keyOwner('forgot-key')));
    }

    // Connections from before.

    public function testTheMigrationLeavesExistingConnectionsAsTheyAreAndGoesBothWays(): void
    {
        $db = $this->createStub(Database::class);
        $db->method('getPdo')->willReturn($this->pdo);
        $db->method('exec')->willReturnCallback(fn (string $sql): int => (int) $this->pdo->exec($sql));

        AddAskBeforeChanges::down($db);
        $this->oldKey('old');
        AddAskBeforeChanges::up($db);
        AddAskBeforeChanges::up($db);

        self::assertFalse($this->askFirst->asks($this->keyOwner('old')));
        self::assertFalse($this->askFirst->asks($this->principal('claude')), 'signed in before');
        self::assertFalse($this->keys->listForUser(self::RANA, self::TENANT)[0]['asks_first'], 'the list says so');
        self::assertFalse($this->apps->list(self::TENANT, self::RANA)[0]['asksFirst']);

        $this->createForm('Orders');
        self::assertSame(['form Orders'], $this->ran);
        self::assertTrue($this->askFirst->asks($this->signedInApp('new')));
        $this->oldKey('written after, without the choice');
        self::assertTrue($this->askFirst->asks($this->keyOwner('written after, without the choice')));
    }

    public function testThePersonChangesItAndItAppliesFromTheNextCall(): void
    {
        self::assertSame(200, $this->setApp(false)->getStatusCode());
        $this->createForm('Orders');
        self::assertSame(['form Orders'], $this->ran);

        self::assertSame(200, $this->setApp(true)->getStatusCode());
        $this->askedFor('Menu');
        self::assertSame(['form Orders'], $this->ran);
    }

    public function testAKeyCanBeChangedLater(): void
    {
        $jti    = $this->makeKey([])['jti'];
        $change = function (bool $asks, int $profile = self::RANA) use ($jti): int {
            $_COOKIE['access_token'] = $this->accessToken($profile);
            return $this->keysApi->updateAsksFirst($this->http('PATCH', ['asksFirst' => $asks]), ['jti' => $jti])->getStatusCode();
        };
        self::assertSame(404, $change(false, self::OMAR), 'someone else’s connection');
        self::assertTrue($this->askFirst->asks($this->keyOwner($jti)));
        self::assertSame(200, $change(false));
        self::assertFalse($this->askFirst->asks($this->keyOwner($jti)));
    }

    public function testAnAppThatSignsInAgainAfterItWasRemovedAsksAgain(): void
    {
        $this->setApp(false);
        $this->apps->revoke($this->appId(), self::TENANT, self::RANA, self::RANA);
        $this->pdo->exec("UPDATE mcp_connected_apps SET revoked_at = '2026-01-01 00:00:00'");

        self::assertTrue($this->askFirst->asks($this->signedInApp('claude')));
    }

    public function testAnAppThatWasRemovedAndIsAllowedAgainAsksAgain(): void
    {
        $this->setApp(false);
        self::assertFalse($this->askFirst->asks($this->principal('claude')));
        $id = $this->appId();
        self::assertTrue($this->apps->revoke($id, self::TENANT, self::RANA, self::RANA));
        self::assertSame(200, $this->appsApi->allowMine($this->http('POST'), ['id' => (string) $id])->getStatusCode());

        self::assertTrue($this->askFirst->asks($this->principal('claude')));
        self::assertTrue($this->apps->list(self::TENANT, self::RANA)[0]['asksFirst'], 'the list says so');
        $this->askedFor('Orders');
        self::assertSame([], $this->ran);
    }

    // The workspace requires it.

    public function testTheWorkspaceCanRequireItForEveryAppAndAgent(): void
    {
        $this->setApp(false);
        self::assertSame(200, $this->appsApi->updateRequirement($this->http('PUT', ['required' => true]))->getStatusCode());
        self::assertTrue(json_decode($this->appsApi->requirement($this->http('GET'))->getBody(), true)['required']);

        $this->askedFor('Orders');
        self::assertSame(409, $this->setApp(false)->getStatusCode(), 'no way out while it is required');
        self::assertTrue($this->makeKey(['asksFirst' => false])['asks_first']);

        $this->caller = $this->agentAllowedToWrite();
        $id           = $this->askedFor('Menu');
        self::assertSame([], $this->ran);
        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame(['form Menu'], $this->ran);

        $this->appsApi->updateRequirement($this->http('PUT', ['required' => false]));
        $this->createForm('Shifts');
        self::assertSame(['form Menu', 'form Shifts'], $this->ran, 'an agent follows its grant again');
        $this->mayManageForms = false;
        self::assertSame(403, $this->appsApi->updateRequirement($this->http('PUT', ['required' => true]))->getStatusCode());
    }

    // Only the person decides.

    /** @return iterable<string, array{string}> */
    public static function apps(): iterable
    {
        yield 'the app that asked' => ['claude'];
        yield 'another app of the same person' => ['chatgpt'];
        yield 'an agent' => ['agent'];
        yield 'an API key' => ['api_key'];
    }

    #[DataProvider('apps')]
    public function testNoAppApprovesOrChangesTheChoice(string $who): void
    {
        $id    = $this->askedFor('Orders');
        $appId = $this->appId();
        $try   = fn (string $method, array $body = []): Request => $this->http($method, $body, $who === 'api_key' ? 'api_key' : 'mcp');
        if ($who === 'chatgpt') {
            $this->signedInApp($who);
        }
        $calls = [
            fn (): Response => $this->inbox->approve($try('POST'), ['id' => (string) $id]),
            fn (): Response => $this->inbox->bulkApprove($try('POST', ['ids' => [$id]])),
            fn (): Response => $this->inbox->decline($try('POST'), ['id' => (string) $id]),
            fn (): Response => $this->appsApi->updateMine($try('PATCH', ['asksFirst' => false]), ['id' => (string) $appId]),
            fn (): Response => $this->appsApi->updateRequirement($try('PUT', ['required' => false])),
        ];
        foreach ($calls as $i => $call) {
            self::assertSame(403, $call()->getStatusCode(), "call {$i}");
            // Also from inside a tool call, where a route sees the person.
            $user  = $try('POST')->user;
            $inner = $who === 'api_key' ? $call() : McpCallerScope::runAs($user, $call);
            self::assertSame(403, $inner->getStatusCode(), "call {$i} in a tool call");
        }
        self::assertSame([], $this->ran);
        self::assertTrue($this->askFirst->asks($this->principal('claude')));
        self::assertSame([$id], $this->waiting());
    }

    public function testAnAppsOwnKeyDoesNotOpenTheKeyRoutes(): void
    {
        $made                    = $this->makeKey([]);
        $_COOKIE['access_token'] = $made['token'];

        self::assertSame(401, $this->keysApi->updateAsksFirst($this->http('PATCH', ['asksFirst' => false]), ['jti' => $made['jti']])->getStatusCode());
        self::assertSame(401, $this->keysApi->create($this->http('POST', ['name' => 'Second', 'scope' => ['tools:call'], 'asksFirst' => false]))->getStatusCode());
        self::assertTrue($this->askFirst->asks($this->keyOwner($made['jti'])));
    }

    /** @return iterable<string, array{string}> */
    public static function credentials(): iterable
    {
        yield 'a personal key' => ['key'];
        yield 'an agent’s key' => ['agent'];
        yield 'an app that signed in' => ['oauth'];
        yield 'an API key' => ['api_key'];
        yield 'nothing' => ['none'];
    }

    /** Only a signed-in person makes a key, so none can make one that doesn't ask. */
    #[DataProvider('credentials')]
    public function testNoCredentialMakesOrChangesAKey(string $what): void
    {
        $asks  = $this->makeKey([]);
        $token = match ($what) {
            'key'     => $asks['token'],
            'agent'   => $this->makeKey(['agent' => true, 'name' => 'Assistant'])['token'],
            // What Whity ID signs is not one of our own access tokens.
            'oauth'   => (new JwtParser('another-issuer-secret-padded-to-32-chars'))->create(['profile_id' => self::RANA, 'active_tenant_id' => self::TENANT, 'token_epoch' => 0, 'scope' => 'tools:call'], 900, 'access'),
            'api_key' => 'whk_example_not_a_real_key',
            default   => '',
        };
        $count = fn (): int => $this->rows('mcp_tokens');
        $keys  = $count();
        $body  = ['name' => 'Second', 'scope' => ['tools:call'], 'asksFirst' => false];
        foreach (['cookie', 'bearer'] as $as) {
            unset($_COOKIE['access_token']);
            if ($as === 'cookie') {
                $_COOKIE['access_token'] = $token;
            }
            $headers = $as === 'bearer' ? ['Authorization' => 'Bearer ' . $token] : [];
            $request = static fn (string $method, array $body): Request => new Request($method, '/api/mcp/tokens', $headers, (string) json_encode($body));

            self::assertSame(401, $this->keysApi->create($request('POST', $body))->getStatusCode(), $as);
            self::assertSame(401, $this->keysApi->updateAsksFirst($request('PATCH', ['asksFirst' => false]), ['jti' => $asks['jti']])->getStatusCode(), $as);
        }
        self::assertSame($keys, $count());
        self::assertTrue($this->askFirst->asks($this->keyOwner($asks['jti'])));
    }

    /** Also when the person's own cookie is there, as when a call they approve runs. */
    public function testNoAppMakesAKeyFromInsideACall(): void
    {
        $_COOKIE['access_token'] = $this->accessToken(self::RANA);
        $body                    = ['name' => 'Second', 'scope' => ['tools:call'], 'asksFirst' => false];
        foreach (['mcp', 'api_key'] as $type) {
            self::assertSame(401, $this->keysApi->create($this->http('POST', $body, $type))->getStatusCode(), $type);
        }
        $app   = (object) ['profile_id' => self::RANA, 'type' => 'mcp'];
        $inner = McpCallerScope::runAs($app, fn (): Response => $this->keysApi->create($this->http('POST', $body)));
        self::assertSame(401, $inner->getStatusCode());
        self::assertSame(0, $this->rows('mcp_tokens'));
    }

    // The other checks on a call hold for an approved one and for a list too.

    public function testNothingRunsOnceThePlanEnded(): void
    {
        $one  = $this->askedFor('Orders');
        $list = $this->listAskedFor();
        $this->subscriptions->setSubscription(self::TENANT, ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => SubscriptionService::MODE_BLOCK_WRITES]);

        self::assertStringContainsString('plan has ended', $this->approve($one)->getBody());
        $this->approveList($list);
        self::assertStringContainsString('plan has ended', (string) json_encode($this->proposal($list)['item_list']));
        self::assertSame([], $this->ran);

        // Nor is anybody asked to approve what could not run.
        $asks = [
            fn (): array => $this->createForm('Late'),
            fn (): array => ($this->toolsCall)(['name' => 'exams_rename', 'arguments' => ['exam' => 1]], 'bearer'),
            fn (): array => $this->tool('call_operation_for_list', ['operationId' => 'post_api_forms', 'items' => [['name' => 'Late'], ['name' => 'Later']]]),
        ];
        foreach ($asks as $ask) {
            self::assertStringContainsString('plan has ended', self::refusal($ask));
        }
        self::assertSame([], $this->waiting());

        ($this->toolsCall)(['name' => 'get_api_forms', 'arguments' => []], 'bearer');
        self::assertSame(['read'], $this->ran, 'reading goes on');
        $reads = fn (): array => $this->tool('call_operation_for_list', ['operationId' => 'get_api_forms', 'items' => [[]]]);
        self::assertStringContainsString('only reads, so it needs no approval', self::refusal($reads));
    }

    public function testThePermissionTheArgumentsDecideIsCheckedForOneAndForAList(): void
    {
        $asks = fn (): array => ($this->toolsCall)(['name' => 'post_api_records_id', 'arguments' => ['id' => 1, 'action' => 'archive']], 'bearer');
        $asks();
        $one = max([0, ...$this->waiting()]);
        self::assertSame(['records:archive'], $this->proposal($one)['permissions']);
        $items = [['id' => 1, 'action' => 'archive'], ['id' => 2, 'action' => 'archive']];
        $this->tool('call_operation_for_list', ['operationId' => 'post_api_records_id', 'items' => $items]);
        $list = max([0, ...$this->waiting()]);
        self::assertSame(['records:archive'], $this->proposal($list)['permissions']);

        $this->mayManageForms = false;
        foreach ([$asks, fn (): array => $this->tool('call_operation_for_list', ['operationId' => 'post_api_records_id', 'items' => $items])] as $ask) {
            self::assertNotSame('', self::refusal($ask));
        }
        self::assertSame([$one, $list], $this->waiting());
        self::assertSame([], $this->ran);
    }

    // Approving runs it once, with today's rights.

    public function testOneApprovalRunsOnce(): void
    {
        $id = $this->askedFor('Orders');

        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame([409, 'no_longer_waiting'], self::refusedWith($this->approve($id)));
        self::assertSame(['form Orders'], $this->ran);
    }

    public function testNothingRunsOnceTheAppWasRemoved(): void
    {
        $id = $this->askedFor('Orders');
        $this->apps->revoke($this->appId(), self::TENANT, self::RANA, self::RANA);

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
        self::assertSame([$id], $this->waiting(), 'it can still be declined');
    }

    public function testNothingRunsOnceTheKeyWasDisconnected(): void
    {
        $jti          = $this->makeKey([])['jti'];
        $this->caller = $this->keyOwner($jti);
        $id           = $this->askedFor('Orders');
        self::assertTrue($this->keys->revoke($jti, self::RANA, self::TENANT));

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
    }

    public function testNothingRunsOnceAnAdminDeletedTheKey(): void
    {
        $jti          = $this->makeKey([])['jti'];
        $this->caller = $this->keyOwner($jti);
        $id           = $this->askedFor('Orders');
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $admin = new AiPrincipalsApiHandler($this->pdo, $roles);
        self::assertSame(204, $admin->revoke($this->http('DELETE', profile: self::OMAR), ['jti' => $jti])->getStatusCode());

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
        self::assertSame([$id], $this->waiting(), 'it can still be declined');
    }

    /** @return iterable<string, array{string}> */
    public static function goneKeys(): iterable
    {
        yield 'expired' => ["UPDATE mcp_tokens SET expires_at = '2026-01-01 00:00:00' WHERE jti = ?"];
        yield 'its row is gone' => ['DELETE FROM mcp_tokens WHERE jti = ?'];
    }

    #[DataProvider('goneKeys')]
    public function testNothingRunsOnceTheKeyIsNoLongerValid(string $sql): void
    {
        $jti          = $this->makeKey([])['jti'];
        $this->caller = $this->keyOwner($jti);
        $id           = $this->askedFor('Orders');
        $this->pdo->prepare($sql)->execute([$jti]);

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
    }

    public function testAListDoesNotRunOnceTheKeyWasDisconnected(): void
    {
        $jti          = $this->makeKey([])['jti'];
        $this->caller = $this->keyOwner($jti);
        $id           = $this->listAskedFor();
        $this->keys->revoke($jti, self::RANA, self::TENANT);

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approveList($id)));
        self::assertSame([], $this->ran);
    }

    public function testNothingRunsOnceASignedInAgentWasRemoved(): void
    {
        $this->askFirst->require(self::TENANT, true);
        $this->caller = $this->agentAllowedToWrite();
        $this->apps->admit($this->caller, 'Builder', null);
        $id = $this->askedFor('Orders');
        foreach ($this->apps->list(self::TENANT, self::RANA) as $app) {
            $this->apps->revoke($app['id'], self::TENANT, null, self::OMAR);
        }

        self::assertSame([409, 'connection_ended'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
    }

    /** @return iterable<string, array{list<string>, list<string>, bool}> what it had, what it has now, whether it runs */
    public static function newerSignIns(): iterable
    {
        yield 'the same' => [['tools:call'], ['tools:call'], true];
        yield 'one permission, still enough' => [['tools:call'], ['tools:call', 'forms:manage'], true];
        yield 'only reading' => [['tools:call'], ['tools:call', 'forms:read'], false];
        yield 'another area' => [['tools:call', 'toolset:core.forms'], ['tools:call', 'toolset:core.users'], false];
        yield 'the area, only to read' => [['tools:call'], ['tools:call', 'toolset:core.forms:read'], false];
        yield 'no actions at all' => [['tools:call'], ['resources:read'], false];
        yield 'more than it had' => [['tools:call', 'forms:manage'], ['tools:call'], true];
    }

    /**
     * @param list<string> $had
     * @param list<string> $has
     */
    #[DataProvider('newerSignIns')]
    public function testTheSmallerOfWhatItHadAndHasNowWins(array $had, array $has, bool $runs): void
    {
        $app = static fn (array $scope, int $at): McpPrincipal => new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', array_values(array_filter($scope, 'is_string')), 'oauth:t' . $at, clientId: 'claude', issuedAt: time() + $at);
        $this->caller = $app($had, 1000);
        $this->apps->admit($this->caller, null, null);
        $one  = $this->askedFor('Orders');
        $list = $this->listAskedFor();

        $this->apps->admit($app($has, 2000), null, null);
        $this->apps->admit($app($had, 1000), null, null); // its older token, still in use, gives nothing back

        $this->approve($one);
        $this->approveList($list);
        self::assertSame($runs ? ['form Orders', 'form Menu', 'form Rota'] : [], $this->ran);
    }

    public function testNothingRunsOnceThePersonLeftTheWorkspace(): void
    {
        $id = $this->askedFor('Orders');
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = 101');

        self::assertSame([403, 'left_workspace'], self::refusedWith($this->approve($id)));
        self::assertSame([], $this->ran);
    }

    public function testNothingRunsOnceThePersonLostThePermission(): void
    {
        $id                   = $this->askedFor('Orders');
        $this->mayManageForms = false;
        $card                 = json_decode($this->approve($id)->getBody(), true);

        self::assertTrue(($card['data'] ?? $card)['result']['isError']);
        self::assertSame([], $this->ran);
    }

    public function testAskingAgainIsOneQuestionAlsoWithANewToken(): void
    {
        $id           = $this->askedFor('Orders');
        $this->caller = $this->principal('claude', 'token-2');

        self::assertSame($id, $this->askedFor('Orders'));
        self::assertSame([$id], $this->waiting());
        self::assertSame('waiting', json_decode($this->tool('get_proposal', ['id' => $id])['content'][0]['text'], true)['proposal']['status']);
        $asker = (string) $this->proposal($id)['agent_principal_id'];
        self::assertSame('claude', $this->proposals->agentNames(self::TENANT, [$asker])[$asker]['name']);

        $this->caller = $this->signedInApp('chatgpt');
        self::assertTrue($this->tool('get_proposal', ['id' => $id])['isError'], 'another app does not see it');
    }

    public function testARetryDoesNotGetAnOldAnswerForAChangeThatNowAsks(): void
    {
        $this->setApp(false);
        $call = fn (): mixed => ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => 'Orders'], '_meta' => ['idempotencyKey' => 'same-key-1']], 'bearer');
        $call();
        self::assertSame(['form Orders'], $this->ran);
        $this->setApp(true);

        $this->expectException(McpException::class);
        $call();
    }

    // Twenty changes.

    public function testManyChangesAreOneCard(): void
    {
        $items  = array_map(static fn (int $n): array => ['name' => "Form {$n}"], range(1, 20));
        $answer = $this->tool('call_operation_for_list', ['operationId' => 'post_api_forms', 'items' => $items]);
        self::assertFalse($answer['isError'] ?? false, $answer['content'][0]['text']);
        self::assertSame([], $this->ran);

        $waiting = $this->waiting();
        self::assertCount(1, $waiting);
        self::assertSame('oauth', $this->proposal($waiting[0])['principal_kind']);
        $request = $this->http('POST', ['items' => range(2, 20)]);
        self::assertSame(200, $this->inbox->approve($request, ['id' => (string) $waiting[0]])->getStatusCode());
        self::assertCount(19, $this->ran);
    }

    public function testChangesAskedForOneByOneAreApprovedTogether(): void
    {
        $ids = array_map(fn (int $n): int => $this->askedFor("Form {$n}"), range(1, 20));
        self::assertSame(200, $this->inbox->bulkApprove($this->http('POST', ['ids' => $ids]))->getStatusCode());

        self::assertCount(20, $this->ran);
        self::assertSame([], $this->waiting());
    }

    // A plugin's own tools.

    public function testAPluginToolThatAlreadyAsksGivesOneQuestion(): void
    {
        $result = ($this->toolsCall)(['name' => 'exams_grade', 'arguments' => ['exam' => 7]], 'bearer');
        $id     = json_decode($result['content'][0]['text'], true)['proposal']['id'];
        self::assertSame([$id], $this->waiting());
        self::assertNull($this->proposal($id)['principal_kind'], 'it runs as it did before');

        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame(['exams_grade'], $this->ran, 'approving runs it, and asks nothing more');
        self::assertSame([], $this->waiting());
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function changesToRecords(): iterable
    {
        foreach (['trash', 'restore', 'delete', 'tag', 'bulk'] as $action) {
            yield "{$action}, both rules on" => [$action, true];
            yield "{$action}, only the plugin's" => [$action, false];
        }
    }

    /** The plugin holds changes to its records, and the connection asks first too: one question all the same (WHIT-1968). */
    #[DataProvider('changesToRecords')]
    public function testAChangeToAPluginsRecordsIsOneQuestion(string $action, bool $appAsks): void
    {
        $this->setApp($appAsks);
        $change = fn (): array => ($this->toolsCall)(['name' => 'post_api_records_id', 'arguments' => ['id' => 7, 'action' => $action, 'of' => 'Exams']], 'bearer');
        $id     = json_decode($change()['content'][0]['text'], true)['proposal']['id'];
        $change();
        self::assertSame([$id], $this->waiting());
        self::assertNull($this->proposal($id)['principal_kind'], 'the plugin\'s rule decides how it runs, whichever else is on');
        self::assertSame([], $this->ran);

        if ($action === 'delete') {
            // Its one yes also takes the check that it is really them.
            self::assertSame(ProposalTier::NEEDS_VERIFYING, ProposalTier::of($this->proposal($id)['permissions'], null));
            return;
        }
        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame(['record'], $this->ran);
        self::assertSame([], $this->waiting(), 'approving asks nothing more');
        self::assertSame([409, 'no_longer_waiting'], self::refusedWith($this->approve($id)));
        self::assertSame(['record'], $this->ran, 'done once');
    }

    public function testAListOfAPluginsRecordsIsOneQuestion(): void
    {
        $items = [['id' => 1, 'action' => 'trash', 'of' => 'Exams'], ['id' => 2, 'action' => 'trash', 'of' => 'Exams']];
        $this->tool('call_operation_for_list', ['operationId' => 'post_api_records_id', 'items' => $items]);
        $waiting = $this->waiting();
        self::assertCount(1, $waiting);
        self::assertNull($this->proposal($waiting[0])['principal_kind']);

        self::assertSame(200, $this->approveList($waiting[0])->getStatusCode());
        self::assertSame(['record', 'record'], $this->ran, 'each once');
        self::assertSame([], $this->waiting());
    }

    public function testAPluginsOtherToolsFollowTheConnection(): void
    {
        ($this->toolsCall)(['name' => 'exams_list', 'arguments' => ['exam' => 7]], 'bearer');
        self::assertSame(['exams_list'], $this->ran, 'a read');
        ($this->toolsCall)(['name' => 'exams_rename', 'arguments' => ['exam' => 7]], 'bearer');
        self::assertSame(['exams_list'], $this->ran);
        self::assertCount(1, $this->waiting());

        $this->setApp(false);
        ($this->toolsCall)(['name' => 'exams_rename', 'arguments' => ['exam' => 8]], 'bearer');
        self::assertSame(['exams_list', 'exams_rename'], $this->ran, 'as before for a connection that does not ask');
    }

    // An answer nobody could be given.

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function privateTools(): iterable
    {
        yield 'a route' => ['post_api_keys', ['for' => 'Rana'], 'key'];
        yield 'a tool of its own' => ['exams_code', ['exam' => 7], 'exams_code'];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('privateTools')]
    public function testACallWithAPrivateAnswerIsRefusedInsteadOfAskedFor(string $tool, array $arguments, string $ran): void
    {
        $asks = [
            fn (): array => ($this->toolsCall)(['name' => $tool, 'arguments' => $arguments], 'bearer'),
            fn (): array => $this->tool('call_operation_for_list', ['operationId' => $tool, 'items' => [$arguments, []]]),
        ];
        foreach ($asks as $ask) {
            self::assertStringContainsString('answer is private', self::refusal($ask));
        }
        self::assertSame([], $this->waiting());
        self::assertSame([], $this->ran);

        $this->setApp(false);
        $answer = ($this->toolsCall)(['name' => $tool, 'arguments' => $arguments], 'bearer');
        self::assertStringContainsString('a-secret', $answer['content'][0]['text'], 'an app that does not ask is given it');
        self::assertSame([$ran], $this->ran);
    }

    /**
     * It was asked for before the plugin said its answer is private.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('privateTools')]
    public function testAWaitingCallWithAPrivateAnswerDoesNotRun(string $tool, array $arguments, string $ran): void
    {
        $asker = ConnectedApps::askerOf($this->caller);
        $one   = $this->proposals->create(self::TENANT, $asker, self::RANA, $tool, $arguments, ['tools:call'], [], 'Make one', principalKind: 'oauth');
        $item  = ['arguments' => $arguments, 'name' => null, 'diff' => null, 'version' => null, 'status' => 'waiting'];
        $list  = $this->proposals->create(self::TENANT, $asker, self::RANA, $tool, [], ['tools:call'], [], 'Make two', argumentsHash: 'a-list', itemList: ['app' => $asker, 'appName' => 'Claude', 'items' => [$item, $item]], principalKind: 'oauth');

        self::assertStringContainsString('answer is private', $this->approve($one)->getBody());
        $this->approveList($list);
        self::assertStringContainsString('answer is private', (string) json_encode($this->proposal($list)['item_list']));
        self::assertNotContains($ran, $this->ran);
    }

    /** The plugin did not say it beforehand, so core finds out when it is too late. */
    public function testAPrivateAnswerNobodySaidWasPrivateIsNotCalledDone(): void
    {
        $log = $this->divertErrorLog();
        $id  = json_decode(($this->toolsCall)(['name' => 'exams_pin', 'arguments' => ['exam' => 7]], 'bearer')['content'][0]['text'], true)['proposal']['id'];
        $card = json_decode($this->approve($id)->getBody(), true)['data'];
        self::assertSame(['exams_pin'], $this->ran);
        self::assertTrue($card['answerLost']);
        self::assertSame([], $card['links']);

        $this->tool('call_operation_for_list', ['operationId' => 'exams_pin', 'items' => [['exam' => 1], ['exam' => 2]]]);
        $list = json_decode($this->approveList(max([0, ...$this->waiting()]))->getBody(), true)['data'];
        self::assertSame([true, true], array_column($list['items'], 'answerLost'));

        $said = (string) file_get_contents($log);
        self::assertStringContainsString("plugin 'Plugins\\Exams\\ExamsPlugin'", $said);
        self::assertStringContainsString("'answersPrivately' => true", $said);
        self::assertStringNotContainsString('a-secret', $said . json_encode($card) . json_encode($list));
    }

    public function testTheLinksInAnAnswerComeWithTheCard(): void
    {
        $id   = json_decode(($this->toolsCall)(['name' => 'exams_print', 'arguments' => ['exam' => 7]], 'bearer')['content'][0]['text'], true)['proposal']['id'];
        $card = json_decode($this->approve($id)->getBody(), true)['data'];
        self::assertSame(['/admin/exams/7', 'https://paper.example/7'], $card['links']);
        self::assertFalse($card['answerLost']);

        $this->tool('call_operation_for_list', ['operationId' => 'exams_print', 'items' => [['exam' => 1], ['exam' => 2]]]);
        $list = json_decode($this->approveList(max([0, ...$this->waiting()]))->getBody(), true)['data'];
        self::assertSame('/admin/exams/7', $list['items'][1]['links'][0]);
    }

    /** WHIT-2052 covers a secret an answer repeats; an address in the answer is part of it. */
    public function testALinkNeverShowsASecretTheCallWasGiven(): void
    {
        $sent = ['exam' => 7, 'password' => 'open/sesame 9'];
        $id   = json_decode(($this->toolsCall)(['name' => 'exams_share', 'arguments' => $sent], 'bearer')['content'][0]['text'], true)['proposal']['id'];
        $card = json_decode($this->approve($id)->getBody(), true)['data'];
        $this->tool('call_operation_for_list', ['operationId' => 'exams_share', 'items' => [$sent, ['exam' => 8] + $sent]]);
        $list = json_decode($this->approveList(max([0, ...$this->waiting()]))->getBody(), true)['data'];

        self::assertSame(['exams_share', 'exams_share', 'exams_share'], $this->ran);
        foreach ([$card['links'], $list['items'][0]['links'], $list['items'][1]['links']] as $links) {
            self::assertCount(1, $links);
            self::assertStringStartsWith('https://paper.example/', $links[0]);
        }
        self::assertStringNotContainsString('sesame', json_encode([$card, $list, $this->proposal($list['id'])['item_list']['items'][0]['links']], JSON_THROW_ON_ERROR));
    }

    private function divertErrorLog(): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'ask-first');
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', $file);

        return $file;
    }

    // What the app is told beforehand.

    /** A POST that only checks or shows something says so, or an app would ask before looking. */
    public function testCoresChecksAndPreviewsCountAsReading(): void
    {
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $m): null => null);
        $reads   = [
            'post_api_documents_preflight', 'post_api_document_themes_resolve', 'post_api_look_comparisons_preview',
            'post_api_me_permitted_actions', 'post_api_themes_compare', 'post_api_themes_convert', 'post_api_themes_package',
            'post_api_themes_preview', 'post_api_themes_tokens', 'post_api_user_groups_preview', 'post_api_workspace_templates_key_preview',
        ];
        foreach ($reads as $name) {
            self::assertFalse(AskFirst::changes($deriver->toolFor($name) ?? []), $name);
        }
        self::assertTrue(AskFirst::changes($deriver->toolFor('post_api_forms') ?? []));
    }

    public function testTheToolListSaysWhatAsks(): void
    {
        $modes = function (): array {
            $out = [];
            foreach (($this->toolsList)([], 'bearer')['tools'] as $tool) {
                $out[$tool['name']] = $tool['_meta']['dev.whity/agentMode'] ?? null;
            }
            return $out;
        };
        $asking = $modes();
        self::assertSame('ask', $asking['post_api_forms']);
        self::assertSame('ask', $asking['exams_rename']);
        self::assertNotSame('ask', $asking['get_api_forms']);

        $this->setApp(false);
        self::assertNull($modes()['post_api_forms']);
    }

    private function pluginTools(): AuthoredToolRegistry
    {
        $plugin   = 'Plugins\\Exams\\ExamsPlugin';
        $authored = new AuthoredToolRegistry();
        self::assertSame([], $authored->registerToolsets([
            ['id' => '', 'title' => 'Exams', 'description' => 'Exams and their questions.', 'guided' => true],
            ['id' => 'grading', 'title' => 'Grading', 'description' => 'Grade exams.', 'writesNeedApproval' => true],
        ], $plugin, 'Exams'));
        foreach ([['exams_grade', 'grading', false], ['exams_rename', 'exams', false], ['exams_list', 'exams', true]] as [$name, $toolset, $readOnly]) {
            self::assertNull($authored->register([
                'name'               => $name,
                'description'        => "Does {$name}.",
                'inputSchema'        => ['type' => 'object', 'properties' => ['exam' => ['type' => 'integer']]],
                'handler'            => fn (): array => ['ran' => $this->ran[] = $name],
                'requiredPermission' => 'exams:manage',
                'toolset'            => $toolset,
                'annotations'        => ['readOnlyHint' => $readOnly],
            ], $plugin));
        }

        self::assertNull($authored->register([
            'name'               => 'exams_code',
            'description'        => 'Makes a code for a student.',
            'inputSchema'        => ['type' => 'object', 'properties' => ['exam' => ['type' => 'integer']]],
            'handler'            => function (): PrivateAnswer {
                $this->ran[] = 'exams_code';
                return new PrivateAnswer(['code' => 'a-secret']);
            },
            'requiredPermission' => 'exams:manage',
            'answersPrivately'   => true,
        ], $plugin));
        $answers = [
            'exams_pin'   => static fn (): PrivateAnswer => new PrivateAnswer(['pin' => 'a-secret']),
            // Longer than what is kept of an item's answer.
            'exams_print' => static fn (): array => ['text' => str_repeat('x', 1200), 'url' => '/admin/exams/7', 'note' => 'Paper: https://paper.example/7.'],
        ];
        foreach ($answers as $name => $answer) {
            self::assertNull($authored->register([
                'name'               => $name,
                'description'        => "Does {$name}.",
                'inputSchema'        => ['type' => 'object', 'properties' => ['exam' => ['type' => 'integer']]],
                'handler'            => function () use ($name, $answer): mixed {
                    $this->ran[] = $name;
                    return $answer();
                },
                'requiredPermission' => 'exams:manage',
            ], $plugin));
        }

        foreach (['taskaat_update_task', 'taskaat_create_task', 'taskaat_set_output_contract'] as $name) {
            self::assertNull($authored->register([
                'name'               => $name,
                'description'        => 'Changes a task.',
                'inputSchema'        => ['type' => 'object', 'properties' => ['task_id' => ['type' => 'string'], 'text' => ['type' => 'string']]],
                'handler'            => fn (): array => ['ran' => $this->ran[] = $name],
                'requiredPermission' => 'exams:manage',
            ], $plugin));
        }

        self::assertNull($authored->register([
            'name'               => 'exams_share',
            'description'        => 'Shares an exam behind a password.',
            'inputSchema'        => ['type' => 'object', 'properties' => ['exam' => ['type' => 'integer'], 'password' => ['type' => 'string']]],
            'handler'            => function (array $arguments): array {
                $this->ran[] = 'exams_share';
                return ['url' => 'https://paper.example/7?key=' . rawurlencode((string) $arguments['password'])];
            },
            'requiredPermission' => 'exams:manage',
        ], $plugin));

        return $authored;
    }

    /** WHIT-2196: a runner starts what is ready, so the free choice for an app doesn't cover it. */
    public function testMarkingATaskReadyForARunnerAlwaysWaitsForAPerson(): void
    {
        self::assertSame(200, $this->setApp(false)->getStatusCode());
        $call = fn (string $tool, array $arguments): array => ($this->toolsCall)(['name' => $tool, 'arguments' => $arguments], 'bearer');

        $call('taskaat_update_task', ['task_id' => 'BAKE-1', 'agent_ready' => true]);
        $call('taskaat_update_task', ['task_id' => 'BAKE-2', 'agent_ready' => 'yes']);
        $call('taskaat_create_task', ['task_id' => 'BAKE-3', 'agent_ready' => true]);
        self::assertSame([], $this->ran);
        self::assertCount(3, $this->waiting());

        // Taking it back, and anything else, follows the choice.
        $call('taskaat_update_task', ['task_id' => 'BAKE-1', 'agent_ready' => false]);
        $call('taskaat_update_task', ['task_id' => 'BAKE-1', 'text' => 'Count']);
        self::assertCount(2, $this->ran);

        $first = $this->waiting()[0];
        self::assertSame(200, $this->approve($first)->getStatusCode());
        self::assertCount(3, $this->ran);

        // Saying yes once doesn't cover the next one.
        $call('taskaat_update_task', ['task_id' => 'BAKE-9', 'agent_ready' => true]);
        self::assertCount(3, $this->ran);
    }

    /** WHIT-2200: approving what "done" means puts it in the person's name, one by one and in a list. */
    public function testApprovedRulesOfATaskAreThePersonsOwn(): void
    {
        $settings   = new TenantSettingsRepository($this->pdo);
        $connection = new TaskaatConnection(
            $settings,
            new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
            'https://taskaat.test',
            'https://bakery.example.test/tasks/connect',
            'Whity',
            static fn (): array => ['authorization_endpoint' => 'https://taskaat.test/a', 'token_endpoint' => 'https://taskaat.test/t', 'registration_endpoint' => 'https://taskaat.test/r'],
            static fn (): array => ['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 86400],
            static fn (): array => ['client_id' => 'c1'],
        );
        parse_str((string) parse_url($connection->start(self::TENANT, self::RANA), PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);
        $connection->complete(self::TENANT, 'code', $query['state'], self::RANA);
        $rule   = ['id' => 'r1', 'label' => 'Signed.', 'rule' => 'Signed.', 'description' => null, 'kind' => 'judgment', 'severity' => 'blocker'];
        $record = static fn (string $task): array => ['id' => $task, 'status' => 'pending', 'contract' => ['rules' => [$rule], 'edited_at' => 'T1']];
        $client = new TaskaatClient($connection, static fn (string $url, array $payload): array => ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [], 'structuredContent' => $record((string) ((array) $payload['params']['arguments'])['task_id'])]]);
        $setBy  = new TaskRulesSetBy($this->pdo, $client);
        $inbox  = new AgentProposalsApiHandler($this->proposals, $this->toolsCall, connectedApps: $this->apps, membership: new ActiveTenantMembershipGuard($this->pdo), rulesSetBy: $setBy);
        $asked  = static fn (string $task): array => ['task_id' => $task, 'contract' => ['rules' => [['rule' => 'Signed.']]]];

        ($this->toolsCall)(['name' => 'taskaat_set_output_contract', 'arguments' => $asked('BAKE-1')], 'bearer');
        $this->tool('call_operation_for_list', ['operationId' => 'taskaat_set_output_contract', 'items' => [$asked('BAKE-2'), $asked('BAKE-3')]]);
        [$one, $list] = $this->waiting();
        self::assertSame('not_recorded', $setBy->of(self::TENANT, $record('BAKE-1'))['state'] ?? null);

        self::assertSame(200, $inbox->approve($this->http('POST'), ['id' => (string) $one])->getStatusCode());
        self::assertSame(200, $inbox->approve($this->http('POST', ['items' => [1]]), ['id' => (string) $list])->getStatusCode());

        foreach (['BAKE-1', 'BAKE-2'] as $task) {
            $set = $setBy->of(self::TENANT, $record($task));
            self::assertSame(['person', 'Rana'], [$set['state'] ?? null, $set['name'] ?? null], $task);
        }
        self::assertSame('not_recorded', $setBy->of(self::TENANT, $record('BAKE-3'))['state'] ?? null, 'left out of the list');
    }

    public function testAListWithATaskToMarkReadyWaits(): void
    {
        self::assertSame(200, $this->setApp(false)->getStatusCode());

        $this->tool('call_operation_for_list', ['operationId' => 'taskaat_update_task', 'items' => [['task_id' => 'BAKE-1', 'text' => 'Count'], ['task_id' => 'BAKE-2', 'agent_ready' => true]]]);

        self::assertSame([], $this->ran);
        self::assertCount(1, $this->waiting());
    }

    private function principal(string $client, string $token = 'token-1'): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:' . $token, clientId: $client, connectedAt: time() + 5, issuedAt: time() + 5);
    }

    /** As the server admits it on its first call. */
    private function signedInApp(string $client): McpPrincipal
    {
        $principal = $this->principal($client);
        self::assertTrue($this->apps->admit($principal, null, null));

        return $principal;
    }

    private function keyOwner(string $jti): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', ['tools:call'], $jti);
    }

    /** A key as an older release wrote it, saying nothing about asking. */
    private function oldKey(string $jti): void
    {
        $this->pdo->prepare("INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, principal_kind, scope, expires_at)
                             VALUES (?, 101, 1, 'Old key', 'user', '[\"tools:call\"]', ?)")->execute([$jti, gmdate('Y-m-d H:i:s', time() + 86400)]);
    }

    private function agentAllowedToWrite(): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'ai-agent', ['tools:call', 'grant:forms:manage=allow'], 'oauth-agent:builder');
    }

    /** @return array<string, mixed> */
    private function createForm(string $name): array
    {
        return ($this->toolsCall)(['name' => 'post_api_forms', 'arguments' => ['name' => $name]], 'bearer');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        return $this->discovery->call(['name' => $name, 'arguments' => $arguments], 'bearer');
    }

    private function askedFor(string $name): int
    {
        return json_decode($this->createForm($name)['content'][0]['text'], true)['proposal']['id'];
    }

    /**
     * @param \Closure(): array<string, mixed> $ask
     * @return string why it was refused
     */
    private static function refusal(\Closure $ask): string
    {
        try {
            $answer = $ask();
        } catch (McpException $e) {
            return $e->getMessage();
        }
        self::assertTrue($answer['isError'] ?? false, 'it was asked for: ' . json_encode($answer));

        return (string) json_encode($answer, JSON_UNESCAPED_SLASHES);
    }

    private function approveList(int $id): Response
    {
        return $this->inbox->approve($this->http('POST', ['items' => [1, 2]]), ['id' => (string) $id]);
    }

    private function listAskedFor(): int
    {
        $answer = $this->tool('call_operation_for_list', ['operationId' => 'post_api_forms', 'items' => [['name' => 'Menu'], ['name' => 'Rota']]]);
        self::assertFalse($answer['isError'] ?? false, $answer['content'][0]['text']);

        return (int) array_key_last(array_flip($this->waiting()));
    }

    private function rows(string $table): int
    {
        $rows = $this->pdo->query("SELECT COUNT(*) FROM {$table}");
        self::assertNotFalse($rows);

        return (int) $rows->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function proposal(int $id): array
    {
        $proposal = $this->proposals->find($id, self::TENANT);
        self::assertNotNull($proposal);

        return $proposal;
    }

    /** @return list<int> */
    private function waiting(): array
    {
        $rows = $this->pdo->query("SELECT id FROM agent_proposals WHERE status = 'waiting' ORDER BY id");
        self::assertNotFalse($rows);

        return array_map('intval', array_values($rows->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function approve(int $id): Response
    {
        return $this->inbox->approve($this->http('POST'), ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $body */
    private function http(string $method, array $body = [], string $type = 'access', int $profile = self::RANA): Request
    {
        $request       = new Request($method, '/api/example', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profile, 'type' => $type];

        return $request;
    }

    private function appId(): int
    {
        return $this->apps->list(self::TENANT, self::RANA)[0]['id'];
    }

    private function setApp(bool $asks): Response
    {
        return $this->appsApi->updateMine($this->http('PATCH', ['asksFirst' => $asks]), ['id' => (string) $this->appId()]);
    }

    private function accessToken(int $profile): string
    {
        return (new JwtParser(self::SECRET))->create(['profile_id' => $profile, 'active_tenant_id' => self::TENANT, 'token_epoch' => 0], 900, 'access');
    }

    /**
     * @param array<string, mixed> $choice
     * @return array{token: string, jti: string, asks_first: bool}
     */
    private function makeKey(array $choice): array
    {
        $_COOKIE['access_token'] = $this->accessToken(self::RANA);
        $response                = $this->keysApi->create($this->http('POST', ['name' => 'Cursor', 'scope' => ['tools:call']] + $choice));
        self::assertSame(201, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true);
    }

    /**
     * Its status and the fixed code a screen words in the reader's language.
     *
     * @return array{int, ?string}
     */
    private static function refusedWith(Response $answer): array
    {
        return [$answer->getStatusCode(), json_decode($answer->getBody(), true)['details']['code'] ?? null];
    }
}
