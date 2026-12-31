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
use Whity\Auth\RoleChecker;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Mcp\Auth\OAuth\WorkspaceChoices;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\Discovery\QuestionTools;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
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
    private bool $asking = false;
    private ?ToolsListHandler $lists = null;
    /** @var list<int> workspaces where a person removed this app */
    private array $removedIn = [];
    /** @var list<array{int, int}> who was told of a question: workspace, person */
    private array $told = [];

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
        ToolDeriver::clearCache();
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

    // ── A question names its own workspace (WHIT-2304) ───────────────────────

    public function testAQuestionGoesToTheWorkspaceItNamesAndTheChoiceStays(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 8]], $this->token());

        [$asked, $result] = $this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => '@example-bakery']);

        self::assertSame(['id' => 7, 'name' => 'Example Bakery', 'handle' => 'example-bakery'], $asked['workspace']);
        self::assertSame(7, $result['_meta'][WorkspaceTools::META_WORKSPACE]['id']);
        self::assertSame([[7, $profileId]], $this->told, 'the person is told there');
        self::assertEquals([7], array_column($this->stored(), 0));
        self::assertSame(8, $this->chosen($profileId), 'the other conversations stay where they were');

        // Named or not, a question is only seen in its own workspace.
        self::assertSame([], $this->question(QuestionTools::READ)[0]['questions']);
        self::assertSame(8, $this->question(QuestionTools::READ)[0]['workspace']['id']);
        self::assertTrue($this->question(QuestionTools::READ, ['id' => $asked['id'], 'workspace' => 8])[1]['isError'] ?? false);
        self::assertTrue($this->question(QuestionTools::READ, ['takeBack' => $asked['id'], 'workspace' => 8])[1]['isError'] ?? false);
        self::assertSame([$asked['id']], array_column($this->question(QuestionTools::READ, ['workspace' => 'Example Bakery'])[0]['questions'], 'id'));
        self::assertSame([$asked['id']], array_column($this->question(QuestionTools::READ, ['id' => $asked['id'], 'workspace' => '7'])[0]['questions'], 'id'));
    }

    public function testItWorksBeforeAnythingIsChosenAndChoosesNothing(): void
    {
        $profileId = $this->inTwoWorkspaces();

        self::assertTrue($this->question(QuestionTools::ASK, self::QUESTION)[1]['isError'] ?? false, 'without a name, as before');
        self::assertSame(8, $this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => 8])[0]['workspace']['id']);
        self::assertNull($this->chosen($profileId));
    }

    /** Two conversations on one sign-in, in one request and in turn. */
    public function testTwoCallersNamingDifferentWorkspacesDoNotDisturbEachOther(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 7]], $this->token());
        $ask = static fn (string $what, ?int $where): array => ['tools/call', ['name' => QuestionTools::ASK, 'arguments' => ['question' => $what] + ($where === null ? [] : ['workspace' => $where]) + self::QUESTION]];

        $out = $this->batch([$ask('One?', 8), $ask('Two?', 7), $ask('Three?', 8), $ask('Four?', 7), $ask('Nowhere?', null)], $this->token());

        self::assertStringContainsString('must say which one', array_pop($out)['result']['content'][0]['text'] ?? '');
        self::assertSame([8, 7, 8, 7], array_map(static fn (array $o): int => json_decode($o['result']['content'][0]['text'], true)['workspace']['id'], $out));
        self::assertEquals([[8, 'One?'], [7, 'Two?'], [8, 'Three?'], [7, 'Four?']], $this->stored());
        self::assertSame(7, $this->chosen($profileId));
        self::assertNull(TenantContext::getTenantId(), 'nothing is left behind for the next request');
    }

    public function testAWorkspaceThisConnectionMayNotUseIsRefused(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->member($profileId, 9, 'suspended', name: 'Closed Shop');
        $this->member($profileId, 11, name: 'Not Picked');
        $this->member($profileId, 12, name: 'No Assistants');
        $this->member($this->linkedProfile('sub-2'), 10, name: 'Someone Else');
        $this->mcpOn[12] = false;
        $picked = $this->token(['whity_workspaces' => [7, 8, 9, 12]]);

        $answers = [];
        foreach ([9, 10, 11, 12, 999, 0, 'Someone Else', '', null, [7], true] as $wanted) {
            [, $result] = $this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => $wanted], $picked);
            self::assertTrue($result['isError'] ?? false, var_export($wanted, true));
            $answers[] = $result['content'][0]['text'];
        }
        self::assertCount(1, array_unique($answers), 'the answer does not say which of them exist');
        self::assertSame('mcp.workspace.refused', $this->recorded[0][0]);

        // A connection to one workspace may name it, and no other.
        $one = $this->token(['tenant_id' => 7]);
        self::assertSame(7, $this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => 7], $one)[0]['workspace']['id']);
        self::assertTrue($this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => 8], $one)[1]['isError'] ?? false);
        self::assertEquals([7], array_column($this->stored(), 0));
    }

    public function testAnAppRemovedInTheNamedWorkspaceIsRefusedThere(): void
    {
        $this->inTwoWorkspaces();
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 7]], $this->token());
        $this->removedIn = [8];

        $out = $this->rpc('tools/call', ['name' => QuestionTools::ASK, 'arguments' => self::QUESTION + ['workspace' => 8]], $this->token());

        self::assertSame(\Whity\Mcp\Auth\ConnectedApps::REFUSED, $out['error']['message']);
        self::assertSame([], $this->told);
        self::assertSame(7, $this->question(QuestionTools::ASK, self::QUESTION + ['workspace' => 7])[0]['workspace']['id']);
    }

    public function testAClosingWorkspaceRefusesTheCallAndTheNextOneGoesOn(): void
    {
        $this->inTwoWorkspaces();
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 7]], $this->token());
        TenantContext::useGate(static function (int $tenantId): void {
            if ($tenantId === 8) {
                throw new \Whity\Core\Tenant\WorkspaceClosedException($tenantId);
            }
        });
        try {
            $out = $this->batch([
                ['tools/call', ['name' => QuestionTools::ASK, 'arguments' => self::QUESTION + ['workspace' => 8]]],
                ['tools/call', ['name' => QuestionTools::ASK, 'arguments' => self::QUESTION + ['workspace' => 7]]],
            ], $this->token());
        } finally {
            TenantContext::useGate(null);
        }

        self::assertSame('That workspace is closed.', $out[0]['error']['message']);
        self::assertSame(7, json_decode($out[1]['result']['content'][0]['text'], true)['workspace']['id']);
    }

    public function testItWorksThroughCallOperationAndForAnyTool(): void
    {
        $this->inTwoWorkspaces();
        $this->rpc('tools/call', ['name' => WorkspaceTools::CHOOSE, 'arguments' => ['workspace' => 7]], $this->token());

        $through = $this->rpc('tools/call', ['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => QuestionTools::ASK, 'arguments' => self::QUESTION + ['workspace' => 8]]], $this->token())['result'];
        self::assertSame(8, json_decode($through['content'][0]['text'], true)['workspace']['id']);

        $this->asking = false;
        $this->rpc('tools/call', ['name' => 'get_customers', 'arguments' => ['workspace' => 8]], $this->token());
        self::assertSame(8, $this->innerTenant);
        $this->rpc('tools/call', ['name' => 'get_customers'], $this->token());
        self::assertSame(7, $this->innerTenant, 'and without a name it reads in the chosen one');
    }

    // ── A change says where it goes, and its proposal stays there (WHIT-2304) ─

    public function testAChangeThatNamesNoWorkspaceIsRefusedWithWhatToPutRight(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->asksFirst = false;
        $this->choices()->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 7);

        foreach ([
            [['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => 'Flour']]], '"workspace" beside "operationId"'],
            [['name' => 'post_api_notes', 'arguments' => ['text' => 'Flour']], '"workspace" among its arguments'],
            [['name' => 'post_api_payments', 'arguments' => ['workspace' => 3]], '"in_workspace" among its arguments'],
            [['name' => DiscoveryTools::CALL_LIST, 'arguments' => ['operationId' => 'post_api_notes', 'items' => [['text' => 'Flour']]]], '"workspace" among its arguments'],
        ] as [$call, $how]) {
            $refused = $this->rpc('tools/call', $call, $this->token())['result'];
            self::assertTrue($refused['isError'] ?? false, $how);
            $text = $refused['content'][0]['text'];
            foreach (['Nothing was changed', $how, 'Example Bakery (@example-bakery), id 7', 'Olive Grove (@olive-grove), id 8', 'never guess'] as $said) {
                self::assertStringContainsString($said, $text);
            }
            self::assertSame([7, 8], array_column($refused['structuredContent']['workspaces'], 'id'));
        }
        self::assertSame([], $this->ran);
        self::assertSame([], $this->proposals()->listFor(7, $profileId));

        // Put right, it runs there, and everybody else stays where they were.
        $this->change(['text' => 'Flour'], 8);
        self::assertSame([[8, 'Flour']], $this->ran);
        self::assertSame(7, $this->chosen($profileId));
        // Reading is as before.
        self::assertSame(7, $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'get_api_notes']])['in']);
        self::assertSame(8, $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'get_api_notes', 'workspace' => 8]])['in']);
        // An app that already says in the request itself where it goes needs nothing more.
        $this->said(['name' => 'post_api_notes', 'arguments' => ['text' => 'Yeast'], '_meta' => [WorkspaceTools::META_WORKSPACE => ['id' => 7]]]);
        self::assertSame([7, 'Yeast'], $this->ran[1]);
    }

    public function testAConnectionToOneWorkspaceChangesThingsAsBefore(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->asksFirst = false;

        foreach ([['tenant_id' => 8], ['whity_workspaces' => [8]]] as $claims) {
            $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => 'Salt']]], $this->token($claims));
        }
        // It covers all of them, but only one is left.
        $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = ? AND tenant_id = 7")->execute([$profileId]);
        $this->said(['name' => 'post_api_notes', 'arguments' => ['text' => 'Salt']]);

        self::assertSame([[8, 'Salt'], [8, 'Salt'], [8, 'Salt']], $this->ran);
        $other = $this->rpc('tools/call', ['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => 'Salt'], 'workspace' => 7]], $this->token(['tenant_id' => 8]))['result'];
        self::assertTrue($other['isError'] ?? false);
        self::assertCount(3, $this->ran);
    }

    public function testAnOperationKeepsAWorkspaceArgumentOfItsOwn(): void
    {
        $this->inTwoWorkspaces();
        $this->asksFirst = false;

        $this->said(['name' => 'post_api_payments', 'arguments' => ['workspace' => 3, 'in_workspace' => 8]]);
        $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_payments', 'arguments' => ['workspace' => 3], 'workspace' => 7]]);
        // Where it has none, a name among the arguments is one, as for ask_person.
        $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => 'Oil', 'workspace' => 8]]]);
        self::assertSame([[8, 'paid for 3'], [7, 'paid for 3'], [8, 'Oil']], $this->ran);

        $twice = $this->rpc('tools/call', ['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'workspace' => 7, 'arguments' => ['text' => 'Oil', 'workspace' => 8]]], $this->token())['result'];
        self::assertStringContainsString('two different workspaces', $twice['content'][0]['text']);
        self::assertCount(3, $this->ran);
    }

    public function testAChangeInAWorkspaceThePersonDidNotAllowIsRefused(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->member($profileId, 11, name: 'Not Picked');
        $this->member($this->linkedProfile('sub-2'), 10, name: 'Someone Else');
        $picked = $this->token(['whity_workspaces' => [7, 8]]);

        $answers = [];
        foreach ([10, 11, 999, 'Not Picked', null] as $wanted) {
            foreach ([
                ['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => 'Flour'], 'workspace' => $wanted]],
                ['name' => DiscoveryTools::CALL_LIST, 'arguments' => ['operationId' => 'post_api_notes', 'items' => [['text' => 'Flour']], 'workspace' => $wanted]],
                ['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['workspace' => $wanted]],
                ['name' => DiscoveryTools::SEARCH, 'arguments' => ['query' => 'notes', 'workspace' => $wanted]],
            ] as $call) {
                $result = $this->rpc('tools/call', $call, $picked)['result'];
                self::assertTrue($result['isError'] ?? false, var_export($wanted, true));
                $answers[] = $result['content'][0]['text'];
            }
        }
        self::assertCount(1, array_unique($answers), 'the answer does not say which of them exist');
        self::assertSame([], $this->ran);
        $rows = $this->pdo->query('SELECT id FROM agent_proposals');
        self::assertNotFalse($rows);
        self::assertSame([], $rows->fetchAll());
    }

    public function testAProposalBelongsToItsWorkspaceAndIsApprovedOnlyThere(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->choices()->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 7);

        $asked = $this->change(['text' => 'Flour'], 8)['proposal'];
        self::assertSame(['id' => 8, 'name' => 'Olive Grove'], $asked['workspace']);
        $list = $this->said(['name' => DiscoveryTools::CALL_LIST, 'arguments' => ['operationId' => 'post_api_notes', 'items' => [['text' => 'Oil']], 'workspace' => 8]]);
        self::assertSame(8, $list['proposal']['workspace']['id']);
        self::assertStringContainsString('It waits only in the workspace Olive Grove', $list['message']);
        self::assertStringContainsString("get_proposal with id {$asked['id']} and workspace 8", $this->change(['text' => 'Flour'], 8)['message']);

        $read = fn (array $arguments): array => $this->rpc('tools/call', ['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => $arguments], $this->token())['result'];
        self::assertStringContainsString('If you asked in another', $read(['id' => $asked['id']])['content'][0]['text']);
        self::assertSame(['id' => 8, 'name' => 'Olive Grove'], json_decode($read(['id' => $asked['id'], 'workspace' => 8])['content'][0]['text'], true)['proposal']['workspace']);
        self::assertSame([], json_decode($read([])['content'][0]['text'], true)['waiting']);

        // The same person, looking at their other workspace.
        foreach (['approve', 'decline', 'bulkApprove'] as $way) {
            $answer = $this->decide($way, 7, $profileId, $asked['id']);
            self::assertSame($way === 'bulkApprove' ? 200 : 404, $answer->getStatusCode(), $way);
        }
        self::assertSame([], $this->ran);
        self::assertSame('waiting', $this->proposals()->find($asked['id'], 8)['status'] ?? null);

        $approved = $this->decide('approve', 8, $profileId, $asked['id']);
        self::assertSame(200, $approved->getStatusCode(), $approved->getBody());
        self::assertSame(['id' => 8, 'name' => 'Olive Grove'], json_decode($approved->getBody(), true)['data']['workspace']);
        self::assertSame([[8, 'Flour']], $this->ran);
    }

    public function testAProposalFromBeforeStaysValidAndShowsItsWorkspace(): void
    {
        $profileId = $this->inTwoWorkspaces();
        // As the release before wrote it: nothing in the row is new.
        $this->pdo->prepare(
            "INSERT INTO agent_proposals (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, arguments, scope, permissions, summary, status, expires_at, created_at, principal_kind)
             VALUES (7, 'app:old', ?, 'post_api_notes', '{\"text\":\"Sugar\"}', '[\"tools:call\"]', '[\"notes:manage\"]', 'Add a note', 'waiting', '2099-01-01 00:00:00', '2026-12-30 08:00:00', 'oauth')"
        )->execute([$profileId]);
        $id = (int) $this->pdo->lastInsertId();

        $listed = json_decode($this->decide('list', 7, $profileId, $id)->getBody(), true)['data'];
        self::assertSame([['id' => 7, 'name' => 'Example Bakery']], array_column($listed, 'workspace'));
        self::assertSame(200, $this->decide('approve', 7, $profileId, $id)->getStatusCode());
        self::assertSame([[7, 'Sugar']], $this->ran);
    }

    public function testChangesOfTwoCallersDoNotDisturbEachOther(): void
    {
        $profileId = $this->inTwoWorkspaces();
        $this->asksFirst = false;
        $this->choices()->choose($profileId, WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]), 7);
        $call = static fn (string $text, ?int $where): array => ['tools/call', ['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => ['text' => $text]] + ($where === null ? [] : ['workspace' => $where])]];

        $this->batch([$call('One', 8), $call('Two', 7), $call('Nowhere', null), $call('Refused', 999), $call('Three', 8)], $this->token());

        self::assertSame([[8, 'One'], [7, 'Two'], [8, 'Three']], $this->ran);
        self::assertSame(7, $this->chosen($profileId));
        self::assertNull(TenantContext::getTenantId());
    }

    /** @return array<string, array{bool}> */
    public static function waitsOrRuns(): array
    {
        return ['a change that waits' => [true], 'a change that runs' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('waitsOrRuns')]
    public function testTheSameChangeForAnotherWorkspaceIsANewRequest(bool $waits): void
    {
        $this->inTwoWorkspaces();
        $this->asksFirst = $waits;
        $send = fn (int $where, string $key = 'retry-1'): array => $this->rpc('tools/call', [
            'name' => 'post_api_notes', 'arguments' => ['text' => 'Flour', 'workspace' => $where], '_meta' => [ToolsCallHandler::META_IDEMPOTENCY_KEY => $key],
        ], $this->token())['result'];

        $first  = $send(7);
        $second = $send(8);
        $again  = $send(8);

        self::assertSame(7, $first['_meta'][WorkspaceTools::META_WORKSPACE]['id']);
        self::assertArrayNotHasKey(ToolsCallHandler::META_REPLAYED, $second['_meta'], 'never the answer from the other workspace');
        self::assertSame(8, $second['_meta'][WorkspaceTools::META_WORKSPACE]['id']);
        self::assertTrue($again['_meta'][ToolsCallHandler::META_REPLAYED] ?? false, 'a real retry is still the same request');
        if ($waits) {
            $rows = $this->pdo->query('SELECT tenant_id FROM agent_proposals ORDER BY id');
            self::assertNotFalse($rows);
            self::assertEquals([7, 8], $rows->fetchAll(PDO::FETCH_COLUMN));
        } else {
            self::assertSame([[7, 'Flour'], [8, 'Flour']], $this->ran);
        }
    }

    public function testTheToolListSaysHowOnlyWhereTheConnectionCoversSeveral(): void
    {
        $this->inTwoWorkspaces();
        $tools = array_column($this->rpc('tools/list', [], $this->token())['result']['tools'], null, 'name');

        self::assertArrayHasKey('workspace', $tools[DiscoveryTools::CALL]['inputSchema']['properties']);
        self::assertNotContains('workspace', $tools[DiscoveryTools::CALL]['inputSchema']['required'], 'it may only read');
        self::assertContains('workspace', $tools[DiscoveryTools::CALL_LIST]['inputSchema']['required']);
        self::assertContains('workspace', $tools['post_api_notes']['inputSchema']['required']);
        self::assertContains('in_workspace', $tools['post_api_payments']['inputSchema']['required']);
        self::assertNotContains('workspace', $tools['get_api_notes']['inputSchema']['required'] ?? []);

        $one = array_column($this->rpc('tools/list', [], $this->token(['tenant_id' => 7]))['result']['tools'], null, 'name');
        self::assertArrayNotHasKey('workspace', $one[DiscoveryTools::CALL]['inputSchema']['properties']);
        self::assertArrayNotHasKey('workspace', $one['post_api_notes']['inputSchema']['properties']);
    }

    /** @var list<array{int, string}> the changes that really ran: workspace, what */
    private array $ran = [];
    private bool $asksFirst = true;
    private ?ToolsCallHandler $calls = null;

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function said(array $params, ?string $token = null): array
    {
        $result = $this->rpc('tools/call', $params, $token ?? $this->token())['result'];
        self::assertArrayNotHasKey('isError', array_filter($result), $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function change(array $arguments, int $workspace): array
    {
        return $this->said(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_notes', 'arguments' => $arguments, 'workspace' => $workspace]]);
    }

    private function proposals(): AgentProposalRepository
    {
        return new AgentProposalRepository($this->pdo);
    }

    /** The person decides in Whity, with $workspace open. */
    private function decide(string $way, int $workspace, int $profileId, int $id): Response
    {
        if ($this->calls === null) {
            $this->rpc('tools/list', [], $this->token());
        }
        self::assertNotNull($this->calls);
        $inbox   = new AgentProposalsApiHandler($this->proposals(), $this->calls);
        $request = new Request($way === 'list' ? 'GET' : 'POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], $way === 'bulkApprove' ? (string) json_encode(['ids' => [$id]]) : '');
        $request->user = (object) ['profile_id' => $profileId, 'type' => 'access'];
        TenantContext::setTenantId($workspace);
        try {
            return match ($way) {
                'list'        => $inbox->list($request),
                'approve'     => $inbox->approve($request, ['id' => (string) $id]),
                'decline'     => $inbox->decline($request, ['id' => (string) $id]),
                default       => $inbox->bulkApprove($request),
            };
        } finally {
            TenantContext::reset();
        }
    }

    private const QUESTION = ['question' => 'Which photo?', 'options' => ['The counter', 'The shelf'], 'suggested' => 1];

    private function inTwoWorkspaces(): int
    {
        $this->asking = true;
        $profileId = $this->linkedProfile('sub-1');
        $this->member($profileId, 7, name: 'Example Bakery', slug: 'example-bakery');
        $this->member($profileId, 8, name: 'Olive Grove', slug: 'olive-grove');
        return $profileId;
    }

    /** @return list<array<int, mixed>> the workspace and words of each question asked */
    private function stored(): array
    {
        $rows = $this->pdo->query('SELECT tenant_id, question FROM agent_questions ORDER BY id');
        self::assertNotFalse($rows);
        return array_values($rows->fetchAll(PDO::FETCH_NUM));
    }

    private function chosen(int $profileId): ?int
    {
        return $this->choices()->current($profileId, (string) WorkspaceChoices::clientKeyOf(['client_id' => self::GEMINI]));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} what it says, and the whole result
     */
    private function question(string $tool, array $arguments = [], ?string $token = null): array
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token ?? $this->token())['result'];
        $says = json_decode($result['content'][0]['text'], true);
        return [is_array($says) ? $says : [], $result];
    }

    private function whityTools(TokenValidator $validator): DiscoveryTools
    {
        ToolDeriver::clearCache();
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $router = new Router('');
        $router->registerUnversioned('GET', '/api/notes', static fn (): Response => Response::json(['in' => TenantContext::getTenantId()]), null, null, 'notes:read');
        foreach (['notes', 'payments'] as $what) {
            $router->registerUnversioned('POST', '/api/' . $what, function (Request $request): Response {
                $sent = json_decode($request->getBody(), true);
                $this->ran[] = [(int) TenantContext::getTenantId(), $sent['text'] ?? 'paid for ' . $sent['workspace']];
                return Response::json(['ok' => true], 201);
            }, null, null, 'notes:manage');
        }
        $takes   = static fn (string $summary, array $properties): array => ['summary' => $summary, 'tags' => ['notes'], 'request' => ['type' => 'object', 'properties' => $properties]];
        $deriver = new ToolDeriver([
            ['method' => 'GET', 'path' => '/api/notes', 'requiredPermission' => 'notes:read', 'schema' => ['summary' => 'List notes', 'tags' => ['notes']]],
            ['method' => 'POST', 'path' => '/api/notes', 'requiredPermission' => 'notes:manage', 'schema' => $takes('Add a note', ['text' => ['type' => 'string']])],
            ['method' => 'POST', 'path' => '/api/payments', 'requiredPermission' => 'notes:manage', 'schema' => $takes('Record a payment', ['workspace' => ['type' => 'integer']])],
        ], [], $router, static fn (string $m): null => null);
        $this->lists = new ToolsListHandler($deriver, $roles, $validator);
        $this->calls = new ToolsCallHandler($deriver, $router, $roles, $validator, proposals: $this->proposals(), callKeys: new McpCallKeys($this->pdo), askFirst: $this->asksFirst ? new AskFirst($this->pdo) : null);

        return new DiscoveryTools(
            $this->lists,
            $this->calls,
            $validator,
            proposals: new AgentProposalRepository($this->pdo),
            questions: new QuestionTools(new AgentQuestionRepository($this->pdo), function (int $tenantId, int $profileId): void {
                $this->told[] = [$tenantId, $profileId];
            }, workspaceOf: $this->choices()->named(...)),
        );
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
        $whity = $this->asking ? $this->whityTools($validator) : null;
        $tools = new WorkspaceTools($validator, $this->choices(), $this->audit(), $whity === null ? null : $whity->toolNamed(...));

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

        if ($whity !== null) {
            $call = $whity->callHandler();
            self::assertNotNull($this->lists);
            $list = new class ($this->lists) implements MethodHandler {
                public function __construct(private readonly ToolsListHandler $all) {}

                public function __invoke(?array $params, ?string $bearerToken): mixed
                {
                    return ['tools' => [...DiscoveryTools::definitions(), DiscoveryTools::listDefinition(), ...(($this->all)($params, $bearerToken)['tools'] ?? [])]];
                }
            };
        }

        $dispatcher = new Dispatcher([
            'tools/list'     => $tools->wrapList($list),
            'tools/call'     => $tools->wrapCall($call),
            'resources/read' => $tools->wrapRead($read),
        ], $validator, tenantMcpEnabled: fn (int $tenantId): bool => $this->mcpOn[$tenantId] ?? true, connectedApp: fn (McpPrincipal $app): bool => !in_array($app->tenantId, $this->removedIn, true), workspaces: $tools);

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
