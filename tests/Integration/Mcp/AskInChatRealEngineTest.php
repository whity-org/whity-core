<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use Database\Migrations\CreateMcpChatQuestions;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentActionsApiHandler;
use Whity\Api\ConnectedAppsApiHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\Middleware\PaymentWall;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpTokenHandler;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Protocol\McpProtocol;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\Chat\ChatQuestions;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\Discovery\SessionBriefing;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;

/**
 * Everyday changes of an AI app are asked in its chat, with Whity's own question,
 * and nothing else is (WHIT-2352).
 */
final class AskInChatRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER  = 2;
    private const RANA   = 101;
    private const OMAR   = 202;

    private const FORM = ['elicitation' => ['form' => []]];

    private PDO $pdo;
    private AskFirst $askFirst;
    private ConnectedApps $apps;
    private McpTokenService $keys;
    private ToolsCallHandler $toolsCall;
    private DiscoveryTools $discovery;
    private ConnectedAppsApiHandler $appsApi;
    private McpTokenHandler $keysApi;
    private AgentActionsApiHandler $undo;
    private SubscriptionService $subscriptions;
    private ProposalDiffRegistry $previews;
    private McpPrincipal $caller;
    private bool $may = true;
    private string $tagName = 'Urgent';

    /** @var list<string> what really ran */
    private array $ran = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        unset($_COOKIE['access_token']);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
            foreach ([self::TENANT, self::OTHER] as $tenant) {
                $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, ?, 1, 'active', CURRENT_TIMESTAMP)")->execute([$id, $tenant]);
            }
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $ran = function (string $what): \Closure {
            return function (Request $request) use ($what): Response {
                $this->ran[] = trim($what . ' ' . (json_decode($request->getBody(), true)['name'] ?? ''));

                return Response::json(['data' => ['id' => count($this->ran), 'name' => $this->tagName]], 201);
            };
        };
        $undoable = static fn (string $operation): array => ['undo' => ['windowSeconds' => 1800, 'operation' => $operation, 'arguments' => ['id' => '/result/data/id']]];
        $id       = [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]];
        $named    = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $router   = new Router('');
        $routes   = [];
        $add      = static function (string $method, string $path, ?string $permission, array $schema, \Closure $handler) use ($router, &$routes): void {
            $router->registerUnversioned($method, $path, $handler, null, null, $permission);
            $routes[] = ['method' => $method, 'path' => $path, 'requiredPermission' => $permission, 'schema' => $schema + ['tags' => ['tags']]];
        };
        $add('GET', '/api/tags/{id:\d+}', 'tags:read', ['summary' => 'Read a tag', 'parameters' => $id], fn (): Response => Response::json(['data' => ['id' => 7, 'name' => $this->tagName]]));
        $add('POST', '/api/tags', 'tags:manage', ['summary' => 'Create a tag', 'request' => $named, 'mcp' => $undoable('delete_api_tags_id')], $ran('tag'));
        $add('PATCH', '/api/tags/{id:\d+}', 'tags:manage', ['summary' => 'Rename a tag', 'parameters' => $id, 'request' => $named, 'mcp' => $undoable('delete_api_tags_id')], $ran('rename'));
        $add('DELETE', '/api/tags/{id:\d+}', 'tags:manage', ['summary' => 'Delete a tag', 'parameters' => $id, 'mcp' => $undoable('post_api_tags')], $ran('delete'));
        $add('POST', '/api/notes', 'notes:write', ['summary' => 'Write a note', 'request' => $named], $ran('note'));
        $add('POST', '/api/users', 'users:write', ['summary' => 'Add a person', 'request' => $named, 'mcp' => $undoable('delete_api_tags_id')], $ran('person'));
        $add('POST', '/api/orders/{id:\d+}/refund', 'orders:write', ['summary' => 'Refund an order', 'parameters' => $id, 'mcp' => $undoable('delete_api_tags_id')], $ran('refund'));
        $add('POST', '/api/open', null, ['summary' => 'Do something open', 'request' => $named, 'mcp' => ['expose' => true] + $undoable('delete_api_tags_id')], $ran('open'));
        $add('POST', '/api/exams', 'exams:write', ['summary' => 'Create an exam', 'request' => $named, 'mcp' => ['everyday' => true]], $ran('exam'));
        $deriver = new ToolDeriver($routes, [], $router, static fn (string $m): null => null);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->may);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);

        $authored = new AuthoredToolRegistry();
        $authored->registerToolsets([['id' => '', 'title' => 'Council', 'titleAr' => 'المجلس', 'description' => 'Votes.', 'writesNeedApproval' => true]], 'Plugins\\Council\\Council');
        self::assertNull($authored->register([
            'name' => 'council_note', 'description' => 'Write a note of the council.', 'title' => 'Write a note', 'inputSchema' => $named,
            'requiredPermission' => 'council:write', 'undo' => ['windowSeconds' => 1800, 'handler' => static fn (): string => 'undone'],
            'handler' => function (): string {
                $this->ran[] = 'council';
                return 'done';
            },
        ], 'Plugins\\Council\\Council'));

        // A plugin's own everyday work, a mark core refuses, and one on another product's operation.
        foreach (['exams_add_question' => 'exams:write', 'exams_hire' => 'users:write', 'post_api_notes' => 'exams:write'] as $name => $permission) {
            self::assertNull($authored->register([
                'name' => $name, 'description' => 'For exams.', 'title' => 'Add a question', 'inputSchema' => $named, 'requiredPermission' => $permission, 'everyday' => true,
                'handler' => function () use ($name): string {
                    $this->ran[] = $name;
                    return 'done';
                },
            ], 'Plugins\\Exams\\Exams'));
        }
        self::assertNull($authored->register([
            'name' => 'council_vote', 'description' => 'Record a vote.', 'title' => 'Record a vote', 'inputSchema' => $named, 'requiredPermission' => 'council:write', 'everyday' => true,
            'handler' => static fn (): string => 'done',
        ], 'Plugins\\Council\\Council'));

        $jwt                 = new JwtParser('ask-in-chat-test-secret-padded-to-32-chars');
        $audit               = new AuditLogger($this->pdo);
        $this->askFirst      = new AskFirst($this->pdo);
        $this->apps          = new ConnectedApps($this->pdo, null, $audit);
        $this->keys          = new McpTokenService($this->pdo, $jwt);
        $this->previews      = new ProposalDiffRegistry();
        $proposals           = new AgentProposalRepository($this->pdo);
        $actions             = new AgentActionRepository($this->pdo);
        $this->subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)));
        $this->toolsCall     = new ToolsCallHandler(
            $deriver,
            $router,
            $roles,
            $tokens,
            auditLogger: $audit,
            authoredTools: $authored,
            proposals: $proposals,
            proposalDiffs: $this->previews,
            actions: $actions,
            callKeys: new McpCallKeys($this->pdo),
            connectedApps: $this->apps,
            approvalsUrl: 'https://whity.example/admin/approvals',
            askFirst: $this->askFirst,
            chatQuestions: new ChatQuestions($this->pdo),
        );
        $this->toolsCall->setPaymentWall(new PaymentWall($this->subscriptions));
        $this->toolsCall->setRecordVersion(fn (string $path): ?string => str_starts_with($path, '/api/tags/') ? hash('sha256', $this->tagName) : null);
        $this->discovery = new DiscoveryTools(new ToolsListHandler($deriver, $roles, $tokens, $authored, $this->askFirst), $this->toolsCall, $tokens, new SessionBriefing(askFirst: $this->askFirst), proposals: $proposals);
        $this->appsApi   = new ConnectedAppsApiHandler($this->apps, $roles, $this->askFirst, $audit);
        $this->keysApi   = new McpTokenHandler(new TokenValidator($jwt, $this->pdo), $this->keys, askFirst: $this->askFirst);
        $this->undo      = new AgentActionsApiHandler($actions, $this->toolsCall);
        $this->caller    = $this->signedIn('claude');
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        unset($_COOKIE['access_token']);
    }

    // The question, and the yes.

    public function testAnEverydayChangeIsAskedInTheChatAndRunsOnYes(): void
    {
        $asked = $this->ask();

        self::assertSame([], $this->ran);
        self::assertSame('input_required', $asked['resultType']);
        $request = $asked['inputRequests']['approve'];
        self::assertSame('elicitation/create', $request['method']);
        self::assertSame('{"type":"object","properties":{}}', json_encode($request['params']['requestedSchema']), 'nothing to fill in, and nothing required');
        self::assertSame('The app “Claude” asks to make this change in Whity, in the workspace “Example Bakery”: Create a tag. Name: “Later”. Say yes only if you want this.', $request['params']['message']);

        $done = $this->answer($asked);
        self::assertSame(['tag Later'], $this->ran);
        self::assertArrayNotHasKey('resultType', $done);
        self::assertSame(0, $this->rows('agent_proposals'), 'no approval item');
        self::assertSame(0, $this->rows('notifications'), 'and nobody is told');

        $entry = $this->all("SELECT actor_user_id, metadata FROM audit_log WHERE action = 'mcp.change.approved_in_chat'");
        self::assertCount(1, $entry);
        self::assertSame(self::RANA, (int) $entry[0]['actor_user_id']);
        $said = json_decode((string) $entry[0]['metadata'], true);
        self::assertSame(['Claude', 'post_api_tags', 'question'], [$said['name'], $said['tool'], $said['way']]);
        self::assertStringNotContainsString('Later', (string) $entry[0]['metadata'], 'never what was written');
    }

    /** What goes over the wire on 2026-07-28 keeps the question's own type. */
    public function testTheProtocolLeavesTheQuestionAsItIs(): void
    {
        $sent = McpProtocol::adaptResult('tools/call', $this->ask(), McpProtocol::MODERN);
        self::assertSame('input_required', $sent['resultType']);
        self::assertArrayNotHasKey('structuredContent', $sent);
        self::assertSame('complete', McpProtocol::adaptResult('tools/call', ['content' => []], McpProtocol::MODERN)['resultType']);
    }

    public function testItWorksThroughCallOperation(): void
    {
        $call  = ['name' => 'call_operation', 'arguments' => ['operationId' => 'post_api_tags', 'arguments' => ['name' => 'Later']], '_meta' => $this->meta()];
        $asked = $this->discovery->call($call, 'bearer');
        self::assertSame('input_required', $asked['resultType']);

        $this->discovery->call($call + $this->yes($asked), 'bearer');
        self::assertSame(['tag Later'], $this->ran);
    }

    public function testThePersonCanUndoItAsAnApprovedOne(): void
    {
        $done   = $this->answer($this->ask());
        $action = $done['_meta'][ToolsCallHandler::META_UNDO]['actionId'];

        $list = json_decode($this->undo->list($this->http('GET'))->getBody(), true)['data'];
        self::assertSame([$action], array_column($list, 'id'));
        self::assertSame(200, $this->undo->undo($this->http('POST'), ['id' => (string) $action])->getStatusCode());
        self::assertSame(['tag Later', 'delete'], $this->ran);
    }

    public function testARecordIsAskedAboutByItsName(): void
    {
        $asked = $this->ask('patch_api_tags_id', ['id' => 7, 'name' => 'Later']);

        self::assertStringContainsString('Rename a tag “Urgent”. Name: “Later”.', $asked['inputRequests']['approve']['params']['message']);
    }

    /** @return iterable<string, array{string}> */
    public static function noes(): iterable
    {
        yield 'no' => ['decline'];
        yield 'closed' => ['cancel'];
    }

    #[DataProvider('noes')]
    public function testANoDoesNothingAndLeavesNothingWaiting(string $answer): void
    {
        $asked  = $this->ask();
        $result = $this->answer($asked, $answer);

        self::assertStringContainsString('Nothing was done', $result['content'][0]['text']);
        self::assertArrayNotHasKey('isError', $result, 'an ordinary answer');
        self::assertSame(0, $this->rows('agent_proposals'));

        $this->answer($asked);
        self::assertSame([], $this->ran, 'and a yes after it counts for nothing');
    }

    // A code is for one yes.

    public function testACodeWorksOnce(): void
    {
        $asked = $this->ask();
        $this->answer($asked);
        $again = $this->answer($asked);

        self::assertTrue($again['isError']);
        self::assertSame(['tag Later'], $this->ran);
    }

    /** @return iterable<string, array{string}> */
    public static function otherUses(): iterable
    {
        foreach (['another person', 'another app', 'another workspace', 'other arguments', 'another operation', 'too late', 'made up'] as $how) {
            yield $how => [$how];
        }
    }

    #[DataProvider('otherUses')]
    public function testACodeIsNoGoodForAnythingElse(string $how): void
    {
        $asked = $this->ask();
        $tool  = 'post_api_tags';
        $args  = ['name' => 'Later'];
        switch ($how) {
            case 'another person':
                $this->caller = $this->signedIn('claude', self::OMAR);
                break;
            case 'another app':
                $this->caller = $this->signedIn('cursor');
                break;
            case 'another workspace':
                TenantContext::reset();
                TenantContext::setTenantId(self::OTHER);
                $this->caller = $this->signedIn('claude', tenant: self::OTHER);
                break;
            case 'other arguments':
                $args['name'] = 'Something else';
                break;
            case 'another operation':
                $tool = 'patch_api_tags_id';
                $args = ['id' => 7, 'name' => 'Later'];
                break;
            case 'too late':
                $this->pdo->prepare('UPDATE mcp_chat_questions SET expires_at = ?')->execute([gmdate('Y-m-d H:i:s', time() - 1)]);
                break;
            default:
                $asked['requestState'] = 'made-up';
        }
        $result = $this->answer($asked, 'accept', $tool, $args);

        self::assertTrue($result['isError'] ?? false, (string) json_encode($result));
        self::assertSame([], $this->ran);
        self::assertSame(0, $this->rows('agent_proposals'));
    }

    /** The code is for four minutes at least: an app's person may take that long. */
    public function testAnAnswerAfterFiveMinutesCounts(): void
    {
        $asked = $this->ask();
        $row   = $this->all('SELECT created_at, expires_at FROM mcp_chat_questions')[0];
        self::assertGreaterThanOrEqual(300, strtotime((string) $row['expires_at']) - strtotime((string) $row['created_at']));
        $this->answer($asked);
        self::assertSame(['tag Later'], $this->ran);
    }

    public function testOnlyHashesAreKept(): void
    {
        $asked = $this->ask();
        $row   = json_encode($this->all('SELECT * FROM mcp_chat_questions'));

        self::assertStringNotContainsString($asked['requestState'], (string) $row);
        self::assertStringNotContainsString('Later', (string) $row);
    }

    public function testACodeWithoutAnAnswerIsAskedAgain(): void
    {
        $asked = $this->ask();
        $again = $this->send('post_api_tags', ['name' => 'Later'], ['requestState' => $asked['requestState']]);

        self::assertSame('input_required', $again['resultType']);
        self::assertSame([], $this->ran);
    }

    // What changed between the question and the yes.

    public function testWhatChangedMeanwhileIsAskedAgain(): void
    {
        $asked         = $this->ask('patch_api_tags_id', ['id' => 7, 'name' => 'Later']);
        $this->tagName = 'Very urgent';
        $again         = $this->answer($asked, 'accept', 'patch_api_tags_id', ['id' => 7, 'name' => 'Later']);

        self::assertSame([], $this->ran);
        self::assertSame('input_required', $again['resultType']);
        self::assertStringStartsWith('It changed after you were asked', $again['inputRequests']['approve']['params']['message']);
        self::assertStringContainsString('“Very urgent”', $again['inputRequests']['approve']['params']['message']);

        self::assertTrue($this->answer($asked, 'accept', 'patch_api_tags_id', ['id' => 7, 'name' => 'Later'])['isError'], 'the first code is spent');
        $this->answer($again, 'accept', 'patch_api_tags_id', ['id' => 7, 'name' => 'Later']);
        self::assertSame(['rename Later'], $this->ran);
    }

    public function testAPermissionLostMeanwhileStopsIt(): void
    {
        $asked     = $this->ask();
        $this->may = false;

        $this->expectException(McpException::class);
        try {
            $this->answer($asked);
        } finally {
            self::assertSame([], $this->ran);
        }
    }

    public function testAPlanThatEndedMeanwhileStopsIt(): void
    {
        $asked = $this->ask();
        $this->subscriptions->setSubscription(self::TENANT, ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => SubscriptionService::MODE_BLOCK_WRITES]);

        $this->expectExceptionMessage('plan has ended');
        try {
            $this->answer($asked);
        } finally {
            self::assertSame([], $this->ran);
        }
    }

    public function testARuleOrAChoiceMadeMeanwhileSendsItToWhity(): void
    {
        $asked = $this->ask();
        $this->askFirst->require(self::TENANT, true);
        self::assertStringContainsString('This workspace has AI apps approved in Whity.', $this->waits($this->answer($asked)));

        $this->askFirst->require(self::TENANT, false);
        $asked = $this->ask('post_api_tags', ['name' => 'Second']);
        $this->choose('whity');
        self::assertStringContainsString('Changes by this app are approved in Whity.', $this->waits($this->answer($asked, 'accept', 'post_api_tags', ['name' => 'Second'])));
        self::assertSame([], $this->ran);
    }

    // What the chat never settles.

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function keyActions(): iterable
    {
        yield 'who can do what (tier 3)' => ['post_api_users', ['name' => 'Omar']];
        yield 'a delete' => ['delete_api_tags_id', ['id' => 7]];
        yield 'a refund' => ['post_api_orders_id_refund', ['id' => 7]];
        yield 'no permission of its own' => ['post_api_open', ['name' => 'x']];
        yield 'what can not be undone' => ['post_api_notes', ['name' => 'x']];
        yield 'an area that always waits' => ['council_note', ['name' => 'x']];
    }

    /**
     * The app says it can show the question, and answers it by itself.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('keyActions')]
    public function testKeyActionsGoToWhityAlsoWhenTheAppAnswersByItself(string $tool, array $arguments): void
    {
        $taken = $this->ask()['requestState'];
        foreach ([[], ['requestState' => $taken], ['requestState' => 'made-up']] as $state) {
            $result = $this->send($tool, $arguments, $state + ['inputResponses' => ['approve' => ['action' => 'accept', 'content' => []]]]);
            self::assertStringContainsString('https://whity.example/admin/approvals', $this->waits($result));
        }

        self::assertSame([], $this->ran);
        self::assertSame(1, $this->rows('agent_proposals'));
    }

    /** Both can not be undone, and their product says they are day-to-day work. */
    public function testWhatAProductMarkedIsAskedInTheChat(): void
    {
        foreach (['post_api_exams' => 'exam Later', 'exams_add_question' => 'exams_add_question'] as $tool => $ran) {
            $asked = $this->ask($tool);
            self::assertSame('input_required', $asked['resultType'] ?? null, (string) json_encode($asked));
            $this->ran = [];
            $this->answer($asked, 'accept', $tool);
            self::assertSame([$ran], $this->ran);
        }
        self::assertSame(0, $this->rows('agent_proposals'));
    }

    public function testAMarkNeverBeatsWhitysOwnRules(): void
    {
        foreach (['exams_hire' => 'a change a person confirms', 'post_api_notes' => 'a mark on an operation of another product', 'council_vote' => 'an area that always waits'] as $tool => $why) {
            self::assertStringContainsString('not one of the everyday changes', $this->waits($this->ask($tool)), $why);
        }
        $meta = [McpProtocol::META_VERSION => '2025-11-25'];
        self::assertStringContainsString('can not show', $this->waits(($this->toolsCall)(['name' => 'exams_add_question', 'arguments' => ['name' => 'x'], '_meta' => $meta], 'bearer')));
        $this->askFirst->require(self::TENANT, true);
        self::assertStringContainsString('This workspace has AI apps approved in Whity.', $this->waits($this->ask('exams_add_question')));
        self::assertSame([], $this->ran);
    }

    public function testAListGoesToWhity(): void
    {
        $this->discovery->call(['name' => 'call_operation_for_list', 'arguments' => ['operationId' => 'post_api_tags', 'items' => [['name' => 'a'], ['name' => 'b']]], '_meta' => $this->meta()], 'bearer');

        self::assertSame([], $this->ran);
        self::assertSame(1, $this->rows('agent_proposals'));
    }

    public function testAnAgentIsNeverAskedAboutInTheChat(): void
    {
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'ai-agent', ['tools:call', 'grant:tags:manage=ask'], 'oauth-agent:builder');

        $this->waits($this->ask());
        self::assertSame(1, $this->rows('agent_proposals'));
    }

    /** @return iterable<string, array{array<string, mixed>|null, string}> */
    public static function appsThatCanNotAsk(): iterable
    {
        yield 'it says nothing' => [[], McpProtocol::MODERN];
        yield 'no form' => [['elicitation' => ['url' => []]], McpProtocol::MODERN];
        yield 'not an object' => [['elicitation' => true], McpProtocol::MODERN];
        yield 'an older protocol' => [self::FORM, '2025-11-25'];
        yield 'nothing at all' => [null, McpProtocol::MODERN];
    }

    /** @param array<string, mixed>|null $capabilities */
    #[DataProvider('appsThatCanNotAsk')]
    public function testAnAppThatCanNotShowTheQuestionGoesToWhity(?array $capabilities, string $version): void
    {
        $meta = [McpProtocol::META_VERSION => $version] + ($capabilities === null ? [] : [McpProtocol::META_CLIENT_CAPABILITIES => $capabilities]);
        $code = $this->ask()['requestState'];
        $call = ['name' => 'post_api_tags', 'arguments' => ['name' => 'Later'], '_meta' => $meta, 'requestState' => $code, 'inputResponses' => ['approve' => ['action' => 'accept']]];

        self::assertStringContainsString('can not show Whity\'s question', $this->waits(($this->toolsCall)($call, 'bearer')));
        self::assertSame([], $this->ran);
    }

    public function testAnEmptyElicitationMeansAForm(): void
    {
        $asked = ($this->toolsCall)(['name' => 'post_api_tags', 'arguments' => ['name' => 'Later'], '_meta' => [McpProtocol::META_VERSION => McpProtocol::MODERN, McpProtocol::META_CLIENT_CAPABILITIES => ['elicitation' => []]]], 'bearer');

        self::assertSame('input_required', $asked['resultType']);
    }

    public function testWhatCanNotBeShownInFullGoesToWhity(): void
    {
        self::assertStringContainsString('shown in full', $this->waits($this->ask('post_api_tags', ['name' => str_repeat('long ', 900)])));

        $this->previews->register('post_api_tags', static fn (): array => [['label' => 'Name', 'after' => 'x', 'peopleOnly' => true]]);
        self::assertStringContainsString('shown in full', $this->waits($this->ask('post_api_tags', ['name' => 'for people'])));

        $this->previews->register('post_api_tags', static fn (): array => throw new \RuntimeException('down'));
        self::assertStringContainsString('shown in full', $this->waits($this->ask('post_api_tags', ['name' => 'no preview'])));
        self::assertSame([], $this->ran);
    }

    public function testAfterManyQuestionsInAnHourTheRestGoesToWhity(): void
    {
        for ($i = 1; $i <= ChatQuestions::MOST_AN_HOUR; $i++) {
            self::assertSame('input_required', $this->ask('post_api_tags', ['name' => "Tag {$i}"])['resultType']);
        }
        self::assertStringContainsString('many questions', $this->waits($this->ask('post_api_tags', ['name' => 'One more'])));

        $this->pdo->prepare('UPDATE mcp_chat_questions SET created_at = ?')->execute([gmdate('Y-m-d H:i:s', time() - 3601)]);
        self::assertSame('input_required', $this->ask('post_api_tags', ['name' => 'An hour later'])['resultType']);
    }

    public function testWhatWaitsInWhityAlreadyIsNotAskedTwice(): void
    {
        $this->choose('whity');
        $this->waits($this->ask());
        $this->choose('chat');

        self::assertStringContainsString('still waiting', $this->waits($this->ask()));
    }

    // A retry key.

    public function testAKeyNeverKeepsTheQuestionAsTheAnswer(): void
    {
        $key    = ['_meta' => $this->meta() + ['idempotencyKey' => 'same-key']];
        $asked  = $this->send('post_api_tags', ['name' => 'Later'], $key);
        $second = $this->send('post_api_tags', ['name' => 'Later'], $key);
        self::assertSame('input_required', $second['resultType'], 'the same key asks again');

        $this->send('post_api_tags', ['name' => 'Later'], $key + ['requestState' => $asked['requestState'], 'inputResponses' => ['approve' => ['action' => 'decline']]]);
        $done = $this->send('post_api_tags', ['name' => 'Later'], $key + $this->yes($second));
        self::assertSame(['tag Later'], $this->ran);

        $retry = $this->send('post_api_tags', ['name' => 'Later'], $key + $this->yes($second));
        self::assertSame($done['content'], $retry['content'], 'an answer that got lost is given again');
        self::assertTrue($retry['_meta'][ToolsCallHandler::META_REPLAYED]);
        self::assertSame(['tag Later'], $this->ran, 'and it ran once');
    }

    // The three choices.

    public function testThePersonChoosesForAnAppThatSignsIn(): void
    {
        self::assertSame(AskFirst::CHAT, $this->shown(), 'never chosen');
        self::assertSame('input_required', $this->ask()['resultType']);

        self::assertSame(200, $this->choose('whity')->getStatusCode());
        self::assertSame(AskFirst::WHITY, $this->shown());
        $this->waits($this->ask());

        self::assertSame(200, $this->choose('never')->getStatusCode());
        self::assertSame(AskFirst::NEVER, $this->shown());
        $this->ask('post_api_tags', ['name' => 'Free']);
        self::assertSame(['tag Free'], $this->ran);

        self::assertSame(422, $this->choose('sometimes')->getStatusCode());
        self::assertSame(AskFirst::NEVER, $this->shown());
    }

    public function testThePersonChoosesForAPersonalKey(): void
    {
        foreach ([[[], AskFirst::CHAT], [['asks' => 'chat'], AskFirst::CHAT], [['asks' => 'whity'], AskFirst::WHITY], [['asks' => 'never'], AskFirst::NEVER], [['asksFirst' => true], AskFirst::WHITY], [['asksFirst' => false], AskFirst::NEVER]] as [$choice, $mode]) {
            $made = $this->makeKey($choice);
            self::assertSame($mode, $made['asks']);
            self::assertSame($mode, $this->askFirst->modeFor($this->keyOwner($made['jti'])), (string) json_encode($choice));
        }
        $jti = $this->makeKey([])['jti'];
        self::assertSame(200, $this->keysApi->updateAsksFirst($this->http('PATCH', ['asks' => 'whity']), ['jti' => $jti])->getStatusCode());
        self::assertSame(AskFirst::WHITY, $this->askFirst->modeFor($this->keyOwner($jti)));
        $this->caller = $this->keyOwner($this->makeKey([])['jti']);
        self::assertSame('input_required', $this->ask()['resultType'], 'a key asks in the chat too');
    }

    /** It comes back asking, in the place its person last chose. */
    public function testComingBackKeepsWhereItAsks(): void
    {
        foreach (['whity' => AskFirst::WHITY, 'chat' => AskFirst::CHAT] as $choice => $mode) {
            $this->choose($choice);
            $this->choose('never');
            $id = $this->appId();
            $this->apps->revoke($id, self::TENANT, self::RANA, self::RANA);
            self::assertSame(ConnectedApps::ALLOWED, $this->apps->allow($id, self::TENANT, self::RANA, false));
            self::assertSame($mode, $this->askFirst->modeFor($this->caller), $choice);

            $this->choose('never');
            $this->apps->revoke($id, self::TENANT, self::RANA, self::RANA);
            self::assertTrue($this->apps->admit(new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:new', clientId: 'claude', connectedAt: time() + 60, issuedAt: time() + 60), 'Claude', null));
            self::assertSame($mode, $this->askFirst->modeFor($this->caller), $choice);
        }
    }

    /** It waits for the area, so it doesn't say that the person's choice is why. */
    public function testAnAreaThatWaitsSaysSoForAnAppThatNeedNotAsk(): void
    {
        $this->choose('never');

        self::assertStringContainsString('not one of the everyday changes', $this->waits($this->ask('council_note', ['name' => 'x'])));
    }

    public function testAWorkspaceThatRequiresWhityIsUnaffected(): void
    {
        $this->askFirst->require(self::TENANT, true);
        foreach (['chat', 'whity'] as $choice) {
            $this->choose($choice);
            $this->waits($this->ask('post_api_tags', ['name' => $choice]));
        }
        self::assertSame(409, $this->choose('never')->getStatusCode());
        self::assertSame([], $this->ran);
    }

    public function testTheSystemWorkspaceAndANamelessAppWaitInWhity(): void
    {
        foreach ([[0, 'claude'], [self::TENANT, '']] as [$tenant, $client]) {
            $this->pdo->exec("INSERT INTO tenants (id, name, slug) SELECT 0, 'System', 'system' WHERE NOT EXISTS (SELECT 1 FROM tenants WHERE id = 0)");
            self::assertSame(AskFirst::WHITY, $this->askFirst->modeFor($this->signedIn($client, tenant: $tenant)), "{$tenant} {$client}");
        }
    }

    public function testInitSessionSaysWhichWayIsOn(): void
    {
        $says = fn (string $language = 'en'): array => json_decode($this->discovery->call(['name' => 'init_session', 'arguments' => ['language' => $language]], 'bearer')['content'][0]['text'], true);

        self::assertSame('chat', $says()['approvals']);
        self::assertStringContainsString('here in the chat', $says()['askFirst']);
        self::assertStringContainsString('هنا في المحادثة', $says('ar')['askFirst']);
        $this->choose('whity');
        self::assertSame('whity', $says()['approvals']);
        self::assertStringNotContainsString('here in the chat', $says()['askFirst']);
    }

    // Connections from before.

    public function testTheMigrationMovesOnlyWhoSurelyNeverChose(): void
    {
        $this->pdo->exec('DELETE FROM mcp_connected_apps');
        $id = function (string $client, string $first): int {
            $this->signedIn($client);
            $this->pdo->prepare('UPDATE mcp_connected_apps SET first_used_at = ? WHERE app_key = ?')->execute([$first, ConnectedApps::keyOf($this->principal($client))]);

            return (int) $this->all('SELECT MAX(id) AS id FROM mcp_connected_apps')[0]['id'];
        };
        $key = $this->makeKey([])['jti'];
        $off = $this->makeKey(['asks' => 'never'])['jti'];
        $db  = $this->createStub(Database::class);
        $db->method('getPdo')->willReturn($this->pdo);
        $db->method('exec')->willReturnCallback(fn (string $sql): int => (int) $this->pdo->exec($sql));
        CreateMcpChatQuestions::down($db);

        $this->pdo->exec("INSERT INTO audit_log (tenant_id, action, created_at) VALUES (1, 'example.first', '2026-10-01 00:00:00')");
        $this->pdo->exec("INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind, first_used_at, last_used_at, asks_first) VALUES
            (1, 101, '" . ConnectedApps::keyOf($this->principal('untouched')) . "', 'a', 'oauth', '2026-11-01 00:00:00', '2026-11-01 00:00:00', TRUE),
            (1, 101, '" . ConnectedApps::keyOf($this->principal('before-the-log')) . "', 'b', 'oauth', '2026-09-01 00:00:00', '2026-11-01 00:00:00', TRUE),
            (1, 101, '" . ConnectedApps::keyOf($this->principal('chosen')) . "', 'c', 'oauth', '2026-11-01 00:00:00', '2026-11-01 00:00:00', TRUE),
            (1, 101, '" . ConnectedApps::keyOf($this->principal('old')) . "', 'd', 'oauth', '2026-11-01 00:00:00', '2026-11-01 00:00:00', FALSE)");
        $this->pdo->exec("INSERT INTO audit_log (tenant_id, action, target_type, target_id, created_at)
            SELECT 1, 'mcp.app.ask_first_changed', 'mcp_app', id, '2026-11-02 00:00:00' FROM mcp_connected_apps WHERE name = 'c'");
        CreateMcpChatQuestions::up($db);

        $modes = fn (): array => array_map(fn (string $client): string => $this->askFirst->modeFor($this->principal($client)), ['untouched', 'before-the-log', 'chosen', 'old']);
        self::assertSame(['chat', 'whity', 'whity', 'never'], $modes());
        self::assertSame('whity', $this->askFirst->modeFor($this->keyOwner($key)), 'its form offered the choice');
        self::assertSame('never', $this->askFirst->modeFor($this->keyOwner($off)));

        $id('new', '2026-12-01 00:00:00');
        $fresh = $this->makeKey([])['jti'];
        CreateMcpChatQuestions::up($db);
        self::assertSame('chat', $this->askFirst->modeFor($this->principal('new')), 'running it again changes nobody');
        self::assertSame('chat', $this->askFirst->modeFor($this->keyOwner($fresh)));
        self::assertSame(['chat', 'whity', 'whity', 'never'], $modes());
    }

    public function testOldQuestionsAreDeletedAfterADay(): void
    {
        $this->ask();
        self::assertSame(0, (new ChatQuestions($this->pdo))->prune());
        $this->pdo->prepare('UPDATE mcp_chat_questions SET created_at = ?')->execute([gmdate('Y-m-d H:i:s', time() - 90000)]);
        self::assertSame(1, (new ChatQuestions($this->pdo))->prune());
    }

    // Helpers.

    /** @return array<string, mixed> */
    private function meta(): array
    {
        return [McpProtocol::META_VERSION => McpProtocol::MODERN, McpProtocol::META_CLIENT_CAPABILITIES => self::FORM];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function send(string $tool, array $arguments, array $more = []): array
    {
        return ($this->toolsCall)($more + ['name' => $tool, 'arguments' => $arguments, '_meta' => $this->meta()], 'bearer');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function ask(string $tool = 'post_api_tags', array $arguments = ['name' => 'Later']): array
    {
        return $this->send($tool, $arguments);
    }

    /**
     * @param array<string, mixed> $asked
     * @return array<string, mixed>
     */
    private function yes(array $asked, string $answer = 'accept'): array
    {
        return ['requestState' => $asked['requestState'], 'inputResponses' => ['approve' => ['action' => $answer, 'content' => []]]];
    }

    /**
     * @param array<string, mixed> $asked
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function answer(array $asked, string $answer = 'accept', string $tool = 'post_api_tags', array $arguments = ['name' => 'Later']): array
    {
        return $this->send($tool, $arguments, $this->yes($asked, $answer));
    }

    /**
     * It waits in Whity; what the app is told.
     *
     * @param array<string, mixed> $result
     */
    private function waits(array $result): string
    {
        $said = json_decode((string) ($result['content'][0]['text'] ?? ''), true);
        self::assertSame('waiting', $said['proposal']['status'] ?? null, (string) json_encode($result));

        return $said['message'];
    }

    private function principal(string $client, int $person = self::RANA, int $tenant = self::TENANT): McpPrincipal
    {
        return new McpPrincipal($person, $person, $tenant, 'oauth', ['tools:call'], 'oauth:token', clientId: $client, connectedAt: time() + 5, issuedAt: time() + 5);
    }

    private function signedIn(string $client, int $person = self::RANA, int $tenant = self::TENANT): McpPrincipal
    {
        $principal = $this->principal($client, $person, $tenant);
        self::assertTrue($this->apps->admit($principal, 'Claude', null));

        return $principal;
    }

    private function keyOwner(string $jti): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', ['tools:call'], $jti);
    }

    private function appId(): int
    {
        return $this->apps->list(self::TENANT, self::RANA)[0]['id'];
    }

    private function shown(): ?string
    {
        return $this->apps->list(self::TENANT, self::RANA)[0]['asks'];
    }

    private function choose(string $asks): Response
    {
        return $this->appsApi->updateMine($this->http('PATCH', ['asks' => $asks]), ['id' => (string) $this->appId()]);
    }

    /**
     * @param array<string, mixed> $choice
     * @return array{token: string, jti: string, asks: string}
     */
    private function makeKey(array $choice): array
    {
        $_COOKIE['access_token'] = (new JwtParser('ask-in-chat-test-secret-padded-to-32-chars'))->create(['profile_id' => self::RANA, 'active_tenant_id' => self::TENANT, 'token_epoch' => 0], 900, 'access');
        $response                = $this->keysApi->create($this->http('POST', ['name' => 'Cursor', 'scope' => ['tools:call']] + $choice));
        self::assertSame(201, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true);
    }

    /** @param array<string, mixed> $body */
    private function http(string $method, array $body = []): Request
    {
        $request       = new Request($method, '/api/example', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::RANA, 'active_tenant_id' => self::TENANT, 'type' => 'access'];

        return $request;
    }

    private function rows(string $table): int
    {
        return count($this->all("SELECT 1 FROM {$table}"));
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql): array
    {
        $found = $this->pdo->query($sql);
        self::assertNotFalse($found);

        return array_values($found->fetchAll(PDO::FETCH_ASSOC));
    }
}
