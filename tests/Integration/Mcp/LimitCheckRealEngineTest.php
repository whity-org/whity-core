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
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\RequestLanguageResolver;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\LimitCheck;
use Whity\Mcp\Tools\ReadOnlyRun;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolSurfaceRequest;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * WHIT-1991 (SDK 1.275): a plugin's limit is asked before a person is, and once
 * more when they say yes. The workspace here has room for a few courses.
 */
final class LimitCheckRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private ToolsCallHandler $toolsCall;
    private AgentProposalsApiHandler $inbox;
    private McpPrincipal $agent;

    /** How many more courses the plan allows. */
    private int $room = 1;
    private bool $mayCreate = true;
    /** Replaces the route's check, when a test needs one that misbehaves. */
    private ?\Closure $check = null;

    /** @var list<string> what really ran */
    private array $created = [];
    /** @var list<array{calls: int, waiting: int, profile: int, scoped: bool}> how the check was asked */
    private array $asked = [];

    private string|false $errorLog = false;
    private string $log = '';

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->log      = (string) tempnam(sys_get_temp_dir(), 'limit');
        $this->errorLog = ini_set('error_log', $this->log);

        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $limit = function (array $calls, int $waiting, McpToolContext $context): mixed {
            $this->asked[] = ['calls' => count($calls), 'waiting' => $waiting, 'profile' => $context->profileId, 'scoped' => McpCallerScope::active() !== null];
            if ($this->check !== null) {
                return ($this->check)($calls);
            }
            $asked = count($calls) + $waiting;

            return $asked <= $this->room ? null : [
                'say'   => "Your plan has room for {$this->room} more. You asked for {$asked}.",
                'sayAr' => "تتسع خطتك لعدد {$this->room}، وطلبت {$asked}.",
                'left'  => $this->room,
            ];
        };
        $create = function (string $name): string {
            $this->created[] = $name;
            $this->room--;

            return $name;
        };
        $router = new Router('');
        $router->registerUnversioned('POST', '/api/courses', static function (Request $request) use ($create): Response {
            $create((string) (json_decode($request->getBody(), true)['name'] ?? ''));

            return Response::json(['id' => 1], 201);
        }, null, null, 'courses:manage');
        $deriver = new ToolDeriver([[
            'method' => 'POST', 'path' => '/api/courses', 'requiredPermission' => 'courses:manage',
            'schema' => [
                'summary' => 'Create a course', 'tags' => ['courses'], 'mcp' => ['limitCheck' => $limit],
                'request' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            ],
        ]], [], $router, static fn (string $m): null => null);

        $authored = new AuthoredToolRegistry();
        self::assertNull($authored->register([
            'name'               => 'exams_add',
            'description'        => 'Adds an exam.',
            'inputSchema'        => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            'handler'            => static fn (array $arguments): array => ['ran' => $create((string) $arguments['name'])],
            'requiredPermission' => 'courses:manage',
            'limitCheck'         => $limit,
        ], 'Plugins\\Exams\\ExamsPlugin'));

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayCreate);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->agent);

        $settings  = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $languages = new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter());
        (new GlobalSettingsRepository($this->pdo))->set(SettingsRegistry::I18N_ENABLED, 'true');

        $this->agent     = $this->agentOf(self::RANA);
        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->toolsCall = new ToolsCallHandler($deriver, $router, $roles, $tokens, authoredTools: $authored, proposals: $this->proposals);
        $this->toolsCall->setLimitCheck(new LimitCheck($deriver, $authored, new ReadOnlyRun($this->pdo), $this->proposals, new RequestLanguageResolver($this->pdo, $languages, $settings)));
        $this->inbox = new AgentProposalsApiHandler($this->proposals, $this->toolsCall);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        @unlink($this->log);
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAListOverTheLimitReachesNobodyAndTheAppIsToldHowManyFit(): void
    {
        $answer = $this->askForList(13);

        self::assertTrue($answer['isError']);
        self::assertSame(
            'Nothing was asked for. Your plan has room for 1 more. You asked for 13. Left: 1. Tell the person you act for, and ask for no more than that.',
            $answer['content'][0]['text'],
        );
        self::assertSame([], $this->waiting());
        self::assertSame([['calls' => 13, 'waiting' => 0, 'profile' => self::RANA, 'scoped' => true]], $this->asked, 'the whole list at once, as the app that asks');
    }

    #[DataProvider('tools')]
    public function testOneByOneCountsWhatAlreadyWaits(string $tool): void
    {
        $this->room = 2;
        self::assertFalse($this->ask('Botany', $tool)['isError'] ?? false);
        self::assertFalse($this->ask('Zoology', $tool)['isError'] ?? false);

        $third = $this->ask('Geology', $tool);
        self::assertTrue($third['isError']);
        self::assertStringContainsString('room for 2 more. You asked for 3.', $third['content'][0]['text']);
        self::assertCount(2, $this->waiting());

        // A retry of one that waits is still that one, not one too many.
        self::assertStringContainsString('alreadyWaiting', $this->ask('Zoology', $tool)['content'][0]['text']);
    }

    /** @return iterable<string, array{string}> */
    public static function tools(): iterable
    {
        yield 'a route' => ['post_api_courses'];
        yield 'a tool of the plugin' => ['exams_add'];
    }

    public function testItemsOfAWaitingListCountAndSomeoneElsesDoNot(): void
    {
        $this->room = 3;
        self::assertFalse($this->askForList(3)['isError'] ?? false);
        self::assertTrue($this->ask('One more')['isError']);
        self::assertSame(3, $this->asked[1]['waiting']);

        $this->agent = $this->agentOf(self::OMAR);
        self::assertFalse($this->ask('Omar’s own')['isError'] ?? false, 'he is told nothing of what waits for her');
        self::assertSame(0, $this->asked[2]['waiting']);
    }

    public function testItIsAskedAgainAtTheYesAndTheRequestKeepsWaiting(): void
    {
        $this->ask('Botany');
        [$id]       = $this->waiting();
        $this->room = 0;

        $refused = $this->approve($id);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame([
            'error'   => 'Your plan has room for 0 more. You asked for 1.',
            'details' => ['code' => 'over_limit', 'left' => 0],
        ], json_decode($refused->getBody(), true));
        self::assertSame([], $this->created);
        self::assertSame([$id], $this->waiting());

        $together = $this->inbox->bulkApprove($this->http(['ids' => [$id]]));
        self::assertSame([['id' => $id, 'reason' => 'open_on_its_own']], json_decode($together->getBody(), true)['data']['refused']);

        $this->room = 1;
        self::assertSame(200, $this->approve($id)->getStatusCode(), 'there is room again');
        self::assertSame(['Botany'], $this->created);
    }

    public function testAListIsCountedByWhatThePersonKept(): void
    {
        $this->room = 3;
        $this->askForList(3);
        [$id]       = $this->waiting();
        $this->room = 1;

        self::assertSame(409, $this->approve($id, ['items' => [1, 2]])->getStatusCode());
        self::assertSame([$id], $this->waiting());
        self::assertSame(200, $this->approve($id, ['items' => [2]])->getStatusCode());
        self::assertSame(['Course 2'], $this->created);
    }

    public function testThePersonReadsItInTheirLanguage(): void
    {
        $this->ask('Botany');
        [$id]       = $this->waiting();
        $this->room = 0;
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = 101");

        self::assertSame('تتسع خطتك لعدد 0، وطلبت 1.', json_decode($this->approve($id)->getBody(), true)['error']);
    }

    /** It helps; the operation's own check decides. */
    #[DataProvider('brokenChecks')]
    public function testACheckThatFailsStopsNobody(\Closure $check): void
    {
        $this->check = fn (array $calls): mixed => $check($this->pdo);

        self::assertFalse($this->ask('Botany')['isError'] ?? false);
        [$id] = $this->waiting();
        self::assertSame(200, $this->approve($id)->getStatusCode());
        self::assertSame(['Botany'], $this->created);
        self::assertStringContainsString('limit check of post_api_courses failed', (string) file_get_contents($this->log));
    }

    /** @return iterable<string, array{\Closure}> */
    public static function brokenChecks(): iterable
    {
        yield 'it throws' => [static fn (): never => throw new \RuntimeException('no table')];
        yield 'its query fails' => [static fn (PDO $pdo): mixed => $pdo->query('SELECT 1 FROM nothing_here')];
        yield 'it gives no reason' => [static fn (): array => ['left' => 1]];
        yield 'it answers a word' => [static fn (): string => 'no'];
    }

    public function testACheckCanNotChangeAnything(): void
    {
        $this->check = function (): null {
            $this->pdo->exec("UPDATE profiles SET display_name = 'Changed' WHERE id = 101");

            return null;
        };
        $this->ask('Botany');

        $name = $this->pdo->query('SELECT display_name FROM profiles WHERE id = 101');
        self::assertNotFalse($name);
        self::assertSame('Rana', $name->fetchColumn());
    }

    /** Who lost the permission learns nothing from the plugin; the run refuses in core's words. */
    public function testItIsNotAskedForSomeoneWhoMayNoLongerDoIt(): void
    {
        $this->ask('Botany');
        [$id]            = $this->waiting();
        $this->room      = 0;
        $this->asked     = [];
        $this->mayCreate = false;

        self::assertStringNotContainsString('room for', $this->approve($id)->getBody());
        self::assertSame([], $this->asked);
        self::assertSame([], $this->created);
    }

    public function testAToolWithACheckThatIsNoFunctionIsRefusedAtLoad(): void
    {
        $why = (new AuthoredToolRegistry())->register([
            'name' => 'exams_add', 'description' => 'Adds an exam.', 'inputSchema' => ['type' => 'object'],
            'handler' => static fn (): array => [], 'open' => true, 'limitCheck' => 5,
        ], 'Plugins\\Exams\\ExamsPlugin');

        self::assertStringContainsString('non-callable `limitCheck`', (string) $why);
    }

    private function agentOf(int $profile): McpPrincipal
    {
        return new McpPrincipal($profile, $profile, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-study-helper-' . $profile);
    }

    /** @return array<string, mixed> */
    private function ask(string $name, string $tool = 'post_api_courses'): array
    {
        return ($this->toolsCall)(['name' => $tool, 'arguments' => ['name' => $name]], 'bearer');
    }

    /** @return array<string, mixed> */
    private function askForList(int $count): array
    {
        return $this->toolsCall->askForList(
            $this->agent,
            'post_api_courses',
            array_map(static fn (int $n): array => ['name' => "Course {$n}"], range(1, $count)),
            new ToolSurfaceRequest(),
        );
    }

    /** @param array<string, mixed> $body */
    private function approve(int $id, array $body = []): Response
    {
        return $this->inbox->approve($this->http($body), ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $body */
    private function http(array $body): Request
    {
        $request       = new Request('POST', '/api/example', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::RANA, 'type' => 'access'];

        return $request;
    }

    /** @return list<int> */
    private function waiting(): array
    {
        $rows = $this->pdo->query("SELECT id FROM agent_proposals WHERE status = 'waiting' ORDER BY id");
        self::assertNotFalse($rows);

        return array_map('intval', array_values($rows->fetchAll(PDO::FETCH_COLUMN)));
    }
}
