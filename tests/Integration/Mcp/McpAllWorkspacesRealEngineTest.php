<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Mcp\Auth\OAuth\WorkspaceChoices;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Tools\WorkspaceTools;

/**
 * One connection, all workspaces (WHIT-1532): a sign-in token that names no
 * workspace, held by a person with several, covers all of them. The app lists
 * them, chooses one, and the choice is remembered per person and app, with the
 * active membership checked again on every call. Real schema, real RSA keys.
 */
final class McpAllWorkspacesRealEngineTest extends TestCase
{
    private const ISSUER   = 'https://auth.whity.test';
    private const RESOURCE = 'https://app.whity.test/mcp';
    private const KID      = 'key-1';
    private const GEMINI   = 'https://gemini.google.com/mcp/client.json';
    private const CLAUDE   = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    private PDO $pdo;
    private string $privatePem;
    /** @var array<string, mixed> */
    private array $jwks;
    /** @var array<int, bool> MCP on, by workspace; absent means on. */
    private array $mcpOn = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $this->privatePem = $pem;
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $this->jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID,
            'n' => self::b64url($details['rsa']['n']), 'e' => self::b64url($details['rsa']['e']),
        ]]];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    // ── The token ────────────────────────────────────────────────────────────

    public function testASingleWorkspaceTokenWorksExactlyAsBefore(): void
    {
        $this->member($this->linkedProfile('sub-1'), 7);

        $principal = $this->verifier()->verify($this->token());

        self::assertSame(7, $principal?->tenantId);
        self::assertFalse($principal->allWorkspaces);
        self::assertTrue($principal->workspaceChosen);
        self::assertNull($principal->clientKey);
    }

    public function testAClaimedWorkspaceIsNotAllWorkspaces(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $principal = $this->verifier()->verify($this->token(['tenant_id' => 8]));

        self::assertSame(8, $principal?->tenantId);
        self::assertFalse($principal->allWorkspaces);
    }

    public function testSeveralWorkspacesWithoutAClaimCoverAllOfThemUntilOneIsChosen(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $principal = $this->verifier()->verify($this->token());

        self::assertNotNull($principal);
        self::assertTrue($principal->allWorkspaces);
        self::assertFalse($principal->workspaceChosen, 'nothing is chosen for the person');
        self::assertSame(7, $principal->tenantId, 'the connection is held in the first, touching nothing there');
        self::assertSame(WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), $principal->clientKey);
    }

    public function testTheChoiceIsRememberedPerPersonAndApp(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $choices = $this->choices();

        $choices->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 8);

        $gemini = $this->verifier()->verify($this->token());
        self::assertSame(8, $gemini?->tenantId);
        self::assertTrue($gemini->workspaceChosen);

        $claude = $this->verifier()->verify($this->token(['client_id' => self::CLAUDE]));
        self::assertFalse($claude?->workspaceChosen, 'another app has its own choice');

        // The latest choice wins, back and forth.
        $choices->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 7);
        self::assertSame(7, $this->verifier()->verify($this->token())?->tenantId);
        $choices->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 8);
        self::assertSame(8, $this->verifier()->verify($this->token())->tenantId);
    }

    public function testASuspensionTakesEffectOnTheNextCallAndNeverFallsBackToAnOlderChoice(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $this->member($profileId, 9);
        $key = WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]);
        $this->choices()->choose($profileId, $key, 7);
        $this->choices()->choose($profileId, $key, 8);

        $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = ? AND tenant_id = 8")->execute([$profileId]);

        $principal = $this->verifier()->verify($this->token());
        self::assertTrue($principal?->allWorkspaces);
        self::assertFalse($principal->workspaceChosen, 'the app must choose again');
        self::assertNull($this->choices()->current($profileId, $key));
    }

    public function testTheSystemTenantIsNeverOfferedNorChosen(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 0);
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        self::assertSame([7, 8], array_column($this->choices()->available($profileId), 'id'));
        $this->expectException(\InvalidArgumentException::class);
        $this->choices()->choose($profileId, 'k', 0);
    }

    public function testAWorkspaceWithMcpOffIsNotOffered(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $this->mcpOn = [7 => false];

        $principal = $this->verifier()->verify($this->token());

        self::assertSame([8], array_column($this->choices()->available($profileId), 'id'));
        self::assertSame(8, $principal?->tenantId);
    }

    public function testMcpOffEverywhereIsRefusedWithWhatToDo(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $this->mcpOn = [7 => false, 8 => false];

        $this->expectException(OAuthTokenRefusedException::class);
        $this->expectExceptionMessage('turned off in all of your workspaces');
        $this->verifier()->verify($this->token());
    }

    public function testAWorkspaceAgentsOwnResourceStillNeedsOneWorkspace(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $this->expectException(OAuthTokenRefusedException::class);
        $this->expectExceptionMessage('"tenant_id" claim');
        $this->verifier()->verify($this->token(['aud' => self::RESOURCE . '/agents/bookkeeper']));
    }

    // ── Some of the person's workspaces ──────────────────────────────────────

    public function testAPickedFewAreTheOnlyOnesListedAndChosen(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7, name: 'Example Bakery');
        $this->member($profileId, 8, name: 'Olive Grove');
        $this->member($profileId, 9, name: 'Corner Cafe');
        // The tenant claim is what an older instance reads; the list wins here.
        $token = $this->token(['tenant_id' => 7, 'whity_workspaces' => [7, 8]]);

        $principal = $this->verifier()->verify($token);
        self::assertTrue($principal?->allWorkspaces);
        self::assertSame([7, 8], $principal->onlyWorkspaces);
        self::assertFalse($principal->workspaceChosen);

        $call = fn (string $name, array $arguments = []): array => $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $token)['result'];

        self::assertSame([7, 8], array_column($call(WorkspaceTools::LIST)['structuredContent']['workspaces'], 'id'));
        foreach ([9, 'Corner Cafe'] as $notPicked) {
            $refused = $call(WorkspaceTools::CHOOSE, ['workspace' => $notPicked]);
            self::assertTrue($refused['isError'] ?? false);
            self::assertStringNotContainsString('Corner Cafe', $refused['content'][0]['text']);
        }
        self::assertTrue($call('get_customers')['isError'], 'nothing is chosen yet');
        self::assertSame(0, $this->innerCalls);

        self::assertArrayNotHasKey('isError', $call(WorkspaceTools::CHOOSE, ['workspace' => 8]));
        $call('get_customers');
        self::assertSame(8, $this->innerTenant);
    }

    public function testAnEarlierChoiceOutsideThePickedFewIsNotUsed(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        foreach ([7, 8, 9] as $tenantId) {
            $this->member($profileId, $tenantId);
        }
        $this->choices()->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 9);

        $principal = $this->verifier()->verify($this->token(['whity_workspaces' => [7, 8]]));

        self::assertSame(7, $principal?->tenantId);
        self::assertFalse($principal->workspaceChosen, 'the app must choose again');
    }

    public function testThePickedFewShrinkButNeverWiden(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        foreach ([7, 8, 9, 10] as $tenantId) {
            $this->member($profileId, $tenantId);
        }
        $suspend = $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = ? AND tenant_id = ?");
        $token = $this->token(['tenant_id' => 7, 'whity_workspaces' => [7, 8]]);

        $suspend->execute([$profileId, 7]);
        $listed = $this->rpc('tools/call', ['name' => WorkspaceTools::LIST], $token)['result'];
        self::assertSame([8], array_column($listed['structuredContent']['workspaces'], 'id'));

        $suspend->execute([$profileId, 8]);
        $this->expectException(OAuthTokenRefusedException::class);
        $this->expectExceptionMessage('any of the workspaces you picked');
        $this->verifier()->verify($token);
    }

    public function testPickedWorkspacesThePersonDoesNotBelongToAreNotReached(): void
    {
        $this->member($this->linkedProfile('sub-1'), 7);
        $this->member($this->linkedProfile('sub-2'), 8);

        $listed = $this->rpc('tools/call', ['name' => WorkspaceTools::LIST], $this->token(['whity_workspaces' => [7, 8]]))['result'];

        self::assertSame([7], array_column($listed['structuredContent']['workspaces'], 'id'));
    }

    public function testAListOfOneIsThatWorkspace(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $principal = $this->verifier()->verify($this->token(['whity_workspaces' => [8]]));

        self::assertSame(8, $principal?->tenantId);
        self::assertFalse($principal->allWorkspaces);
        self::assertNull($principal->onlyWorkspaces);
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableLists(): array
    {
        return [
            'empty'     => [[]],
            'null'      => [null],
            'a number'  => [7],
            'text'      => ['7,8'],
            'text ids'  => [['7', '8']],
            'system'    => [[0, 7]],
            'keyed'     => [['a' => 7, 'b' => 8]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableLists')]
    public function testAListThatCannotBeReadIsRefusedAndNeverTakenForAll(mixed $list): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $this->expectException(OAuthTokenRefusedException::class);
        $this->expectExceptionMessage('must list workspaces');
        $this->verifier()->verify($this->token(['tenant_id' => 7, 'whity_workspaces' => $list]));
    }

    public function testAWorkspaceAgentsOwnResourceRefusesSeveral(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $this->expectException(OAuthTokenRefusedException::class);
        $this->expectExceptionMessage('needs one workspace');
        $this->verifier()->verify($this->token(['aud' => self::RESOURCE . '/agents/bookkeeper', 'whity_workspaces' => [7, 8]]));
    }

    // ── The tools ────────────────────────────────────────────────────────────

    public function testTheWorkspaceToolsAreListedOnlyForAnAllWorkspacesConnection(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $this->member($this->linkedProfile('sub-2'), 7);

        $names = fn (string $token): array => array_column($this->rpc('tools/list', [], $token)['result']['tools'], 'name');

        self::assertSame([WorkspaceTools::LIST, WorkspaceTools::CHOOSE, 'get_customers'], $names($this->token()));
        self::assertSame(['get_customers'], $names($this->token(['sub' => 'sub-2'])), 'one workspace: as before');
    }

    public function testNothingRunsUntilAWorkspaceIsChosenThenEveryResultSaysWhere(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7, name: 'Example Bakery', slug: 'example-bakery');
        $this->member($profileId, 8, name: 'Olive Grove', slug: 'olive-grove');

        $before = $this->rpc('tools/call', ['name' => 'get_customers'], $this->token())['result'];
        self::assertTrue($before['isError']);
        self::assertStringContainsString('choose_workspace', $before['content'][0]['text']);
        self::assertStringContainsString('Olive Grove (@olive-grove), id 8', $before['content'][0]['text']);
        self::assertSame(0, $this->innerCalls, 'the tool did not run');

        $listed = $this->rpc('tools/call', ['name' => WorkspaceTools::LIST], $this->token())['result'];
        self::assertSame([7, 8], array_column($listed['structuredContent']['workspaces'], 'id'));
        self::assertNull($listed['structuredContent']['current']);

        $chosen = $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => '@olive-grove']], $this->token())['result'];
        self::assertArrayNotHasKey('isError', $chosen);
        self::assertStringContainsString('Now working in Olive Grove', $chosen['content'][0]['text']);

        $after = $this->rpc('tools/call', ['name' => 'get_customers'], $this->token());
        $result = $after['result'];
        self::assertSame(1, $this->innerCalls);
        self::assertSame(8, $this->innerTenant, 'it ran in the chosen workspace');
        self::assertSame('Workspace: Olive Grove (@olive-grove)', $result['content'][1]['text']);
        self::assertSame(['id' => 8, 'name' => 'Olive Grove', 'handle' => 'olive-grove'], $result['_meta'][WorkspaceTools::META_WORKSPACE]);
        self::assertSame(['customers' => []], $result['structuredContent'], 'the tool\'s own result is still read as data');
    }

    public function testChoosingByNameOrIdWorksAndAWorkspaceNotOfferedIsRefused(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7, name: 'Example Bakery');
        $this->member($profileId, 8, name: 'Olive Grove');
        $this->member($profileId, 9, 'suspended', name: 'Closed Shop');
        $this->member($this->linkedProfile('sub-2'), 10, name: 'Someone Else');

        $choose = fn (mixed $workspace): array => $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => $workspace]], $this->token())['result'];

        self::assertArrayNotHasKey('isError', $choose('example bakery'));
        self::assertSame(7, $this->choices()->current($profileId, (string) WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI])));
        self::assertArrayNotHasKey('isError', $choose(8));
        foreach ([9, 10, 0, 'Closed Shop', '', null] as $notOffered) {
            self::assertTrue($choose($notOffered)['isError'] ?? false, var_export($notOffered, true));
        }
        self::assertSame(8, $this->choices()->current($profileId, (string) WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI])));
    }

    public function testASuspensionStopsTheNextCallAtOnce(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $this->member($profileId, 9);
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 8]], $this->token());

        $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = ? AND tenant_id = 8")->execute([$profileId]);
        $result = $this->rpc('tools/call', ['name' => 'get_customers'], $this->token())['result'];

        self::assertTrue($result['isError']);
        self::assertSame(0, $this->innerCalls);
    }

    public function testResourcesAreNotReadBeforeAChoice(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);

        $out = $this->rpc('resources/read', ['uri' => 'whity://customers'], $this->token());

        self::assertArrayHasKey('error', $out);
        self::assertStringContainsString('Choose a workspace first', $out['error']['message']);
    }

    public function testASingleWorkspaceTokenGetsNoExtraWordsButItsResultNamesTheWorkspace(): void
    {
        $this->member($this->linkedProfile('sub-1'), 7, name: 'Example Bakery', slug: 'example-bakery');

        $result = $this->rpc('tools/call', ['name' => 'get_customers'], $this->token())['result'];

        self::assertSame(1, $this->innerCalls);
        self::assertCount(1, $result['content'], 'no workspace line added');
        self::assertSame(['id' => 7, 'name' => 'Example Bakery', 'handle' => 'example-bakery'], $result['_meta'][WorkspaceTools::META_WORKSPACE]);
    }

    /** One person in two workspaces, with a connection to one of them. */
    public function testACallForAnotherWorkspaceIsRefusedBeforeItRuns(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $one  = $this->token(['tenant_id' => 7]);
        $for  = static fn (mixed $workspace): array => ['_meta' => [WorkspaceTools::META_WORKSPACE => $workspace]];
        $call = fn (string $token, mixed $workspace): array => $this->rpc('tools/call', ['name' => 'get_customers'] + $for($workspace), $token);

        self::assertArrayHasKey('result', $call($one, ['id' => 7]));
        self::assertSame(1, $this->innerCalls);
        foreach ([['id' => 8], ['id' => '7'], ['id' => null], [], 7, null] as $other) {
            self::assertStringContainsString('another workspace', $call($one, $other)['error']['message'], var_export($other, true));
        }
        self::assertStringContainsString('another workspace', $this->rpc('resources/read', ['uri' => 'whity://customers'] + $for(['id' => 8]), $one)['error']['message']);
        self::assertCount(7, $this->recorded, 'each refusal is in the records, and only those');
        self::assertSame('mcp.workspace.refused', $this->recorded[0][0]);
        self::assertSame(7, $this->recorded[0][1]['tenant_id'], 'of the workspace it would have acted in');
        self::assertSame(['principal_kind' => 'oauth', 'meant_for' => 8, 'tool' => 'get_customers'], $this->recorded[0][1]['metadata']);
        self::assertNull($this->recorded[1][1]['metadata']['meant_for'], 'unreadable values are not copied');
        $this->recorded = [];

        // A connection to all of them, moved by the person's other computer.
        $all = $this->token();
        $choose = fn (int $id): array => $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => $id]] + $for(['id' => 7]), $all);
        $choose(7);
        self::assertArrayHasKey('result', $call($all, ['id' => 7]));
        self::assertSame(2, $this->innerCalls);
        self::assertArrayHasKey('result', $choose(8), 'choosing is how the app moves it back');
        self::assertStringContainsString('another workspace', $call($all, ['id' => 7])['error']['message']);
        self::assertSame(2, $this->innerCalls, 'nothing ran');
        self::assertSame(['mcp.workspace.chosen', 'mcp.workspace.chosen', 'mcp.workspace.refused'], array_column($this->recorded, 0));
        self::assertSame(8, $this->recorded[2][1]['tenant_id']);
    }

    /** Requests sent together: the ones after a change of workspace do not run in the one before it. */
    public function testChoosingAnotherWorkspaceStopsTheRestOfTheSameBatch(): void
    {
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7);
        $this->member($profileId, 8);
        $token  = $this->token();
        $choose = static fn (int $id): array => ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => $id]];
        $this->rpc('tools/call', $choose(7), $token);

        $out = $this->batch([
            ['tools/call', ['name' => 'get_customers']],
            ['tools/call', $choose(8)],
            ['tools/call', ['name' => 'get_customers']],
            ['resources/read', ['uri' => 'whity://customers']],
        ], $token);

        self::assertSame(1, $this->innerCalls, 'only the call before the change ran');
        self::assertSame(7, $this->innerTenant);
        self::assertStringContainsString('Now working in', $out[1]['result']['content'][0]['text']);
        self::assertStringContainsString('workspace changed', $out[2]['error']['message'] ?? '');
        self::assertStringContainsString('workspace changed', $out[3]['error']['message'] ?? '');

        self::assertArrayHasKey('result', $this->rpc('tools/call', ['name' => 'get_customers'], $token));
        self::assertSame(8, $this->innerTenant, 'the next request works in the new one');
    }

    private function audit(): AuditLoggerInterface
    {
        $log = function (string $action, array $options): void {
            $this->recorded[] = [$action, $options];
        };
        return new class ($log) implements AuditLoggerInterface {
            public function __construct(private readonly \Closure $log) {}

            public function record(string $action, array $options = []): void
            {
                ($this->log)($action, $options);
            }
        };
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private int $innerCalls = 0;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $recorded = [];
    private ?int $innerTenant = null;

    /**
     * One JSON-RPC call through a dispatcher wired as public/index.php wires it.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params, string $token): array
    {
        return $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], '2025-06-18', $token);
    }

    /**
     * Several requests in one body, as a 2025-03-26 client may send them.
     *
     * @param list<array{0: string, 1: array<string, mixed>}> $calls
     * @return list<array<string, mixed>>
     */
    private function batch(array $calls, string $token): array
    {
        $body = [];
        foreach ($calls as $i => [$method, $params]) {
            $body[] = ['jsonrpc' => '2.0', 'id' => $i, 'method' => $method, 'params' => $params];
        }

        return array_values($this->send($body, '2025-03-26', $token));
    }

    /**
     * @param array<mixed> $body
     * @return array<mixed>
     */
    private function send(array $body, string $version, string $token): array
    {
        $validator = new TokenValidator(new JwtParser(str_repeat('i', 40)), $this->pdo);
        $validator->acceptOAuthAccessTokens($this->verifier());
        $tools = new WorkspaceTools($validator, $this->choices(), $this->audit());

        $test  = $this;
        $list  = new class implements MethodHandler {
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                return ['tools' => [['name' => 'get_customers', 'inputSchema' => ['type' => 'object']]]];
            }
        };
        $call = new class ($test) implements MethodHandler {
            public function __construct(private readonly McpAllWorkspacesRealEngineTest $test) {}

            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $this->test->ranIn(TenantContext::getTenantId());
                return ['content' => [['type' => 'text', 'text' => '{"customers":[]}']]];
            }
        };
        $read = new class implements MethodHandler {
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                return ['contents' => []];
            }
        };

        $dispatcher = new Dispatcher([
            'tools/list'     => $tools->wrapList($list),
            'tools/call'     => $tools->wrapCall($call),
            'resources/read' => $tools->wrapRead($read),
        ], $validator, tenantMcpEnabled: fn (int $tenantId): bool => $this->mcpOn[$tenantId] ?? true);

        $out = json_decode($dispatcher->handle(
            (string) json_encode($body),
            $token,
            ['mcp-protocol-version' => $version],
        ), true);
        self::assertIsArray($out);
        return $out;
    }

    /** @internal for the stand-in tool */
    public function ranIn(?int $tenantId): void
    {
        $this->innerCalls++;
        $this->innerTenant = $tenantId;
    }

    private function choices(): WorkspaceChoices
    {
        return new WorkspaceChoices($this->pdo, fn (int $tenantId): bool => $this->mcpOn[$tenantId] ?? true);
    }

    private function verifier(): OAuthAccessTokenVerifier
    {
        $http = new class implements HttpClient {
            public function getJson(string $url): ?array
            {
                return $url === 'https://auth.whity.test/.well-known/oauth-authorization-server'
                    ? ['issuer' => 'https://auth.whity.test', 'jwks_uri' => 'https://auth.whity.test/jwks']
                    : null;
            }

            public function postForm(string $url, array $params): ?array
            {
                return null;
            }
        };
        $jwks = new JwksProvider(fn (string $uri): array => $this->jwks);

        return new OAuthAccessTokenVerifier(self::ISSUER, self::RESOURCE, $http, $jwks, $this->pdo, choices: $this->choices());
    }

    /** @param array<string, mixed> $overrides */
    private function token(array $overrides = []): string
    {
        $claims = array_merge([
            'iss'       => self::ISSUER,
            'aud'       => self::RESOURCE,
            'sub'       => 'sub-1',
            'client_id' => self::GEMINI,
            'iat'       => time(),
            'exp'       => time() + 600,
            'jti'       => bin2hex(random_bytes(8)),
            'scope'     => 'tools:call resources:read prompts:read',
        ], $overrides);
        return JWT::encode($claims, $this->privatePem, 'RS256', self::KID);
    }

    private function linkedProfile(string $subject): int
    {
        $this->pdo->prepare(
            'INSERT INTO profiles
                (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (:dn, :ph, false, NULL, 0, 0, NOW(), NOW())'
        )->execute([':dn' => 'Amro Saleh', ':ph' => '']);
        $profileId = (int) $this->pdo->lastInsertId();
        (new ExternalIdentityRepository($this->pdo))->link($profileId, 'whity-auth', self::ISSUER, $subject);
        return $profileId;
    }

    private function member(int $profileId, int $tenantId, string $status = 'active', ?string $name = null, ?string $slug = null): void
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE id = ?');
        $count->execute([$tenantId]);
        if ((int) $count->fetchColumn() === 0) {
            $this->pdo->prepare('INSERT INTO tenants (id, name, slug, created_at) VALUES (:id, :name, :slug, NOW())')
                ->execute([':id' => $tenantId, ':name' => $name ?? 'tenant-' . $tenantId, ':slug' => $slug]);
        }
        $role = $this->pdo->prepare("SELECT id FROM roles WHERE name = 'user' LIMIT 1");
        $role->execute();
        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
             VALUES (:pid, :tid, :rid, NULL, :status, NOW())'
        )->execute([':pid' => $profileId, ':tid' => $tenantId, ':rid' => (int) $role->fetchColumn(), ':status' => $status]);
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
