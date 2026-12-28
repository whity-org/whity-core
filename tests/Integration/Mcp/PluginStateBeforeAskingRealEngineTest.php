<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolSurfaceRequest;

/**
 * WHIT-2162: nobody is asked to approve a call to a plugin's route that could
 * not run, because the plugin is off in the workspace or its paid access ended.
 */
final class PluginStateBeforeAskingRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const RANA = 101;

    private static string $dir;

    private PDO $pdo;
    private CodePluginActivation $activation;
    private Router $router;
    private ToolsCallHandler $call;
    private McpPrincipal $caller;
    private bool $paid = true;
    private bool $mayCount = true;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_ws_asking_' . uniqid();
        mkdir(self::$dir . '/WsCounts', 0755, true);
        // Its name is not its namespace, as for many a real plugin.
        file_put_contents(self::$dir . '/WsCounts/Plugin.php', <<<'PLUGIN'
<?php

declare(strict_types=1);

namespace WsCounts;

use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginAccessInterface;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, PluginAccessInterface
{
    public function getName(): string { return 'StockCounter'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return ['wscounts:use']; }
    public function getHooks(): array { return []; }
    public function getRoutes(): array
    {
        $answer = static fn (Request $r): Response => Response::json(['data' => ['done' => true]]);

        return [
            ['method' => 'POST', 'path' => '/api/wscounts/count', 'handler' => $answer, 'requiredRole' => null, 'requiredPermission' => 'wscounts:use', 'schema' => ['summary' => 'Count the stock', 'operationId' => 'wscounts_count', 'request' => ['type' => 'object', 'properties' => ['shelf' => ['type' => 'integer']]]]],
            ['method' => 'GET', 'path' => '/api/wscounts/total', 'handler' => $answer, 'requiredRole' => null, 'requiredPermission' => 'wscounts:use', 'schema' => ['summary' => 'The total', 'operationId' => 'wscounts_total']],
        ];
    }
    public function getAccess(): ?array { return ['entitlement' => 'wscounts.access', 'product' => 'plugin.ws-counts']; }
}
PLUGIN);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/WsCounts/Plugin.php');
        @rmdir(self::$dir . '/WsCounts');
        @rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch) VALUES (101, 'Rana', 'x', FALSE, 0, 0)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (101, 1, 1, 'active')");
        TenantContext::setTenantId(self::BAKERY);

        $this->router = new Router();
        $this->activation = new CodePluginActivation($this->pdo);
        $loader = new PluginLoader(self::$dir, $this->router, new PermissionRegistry(), new HookManager());
        $loader->setWorkspaceActivation($this->activation);
        $loader->load();
        $this->activation->usePaidAccess(static fn (): array => $loader->getPaidAccess());
        $this->activation->useEntitlements(fn (): bool => $this->paid);
        $this->activation->setAccess('StockCounter', CodePluginActivation::CHOOSE);
        $this->activation->setEnabled(self::BAKERY, 'StockCounter', true);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayCount);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);
        $this->call = new ToolsCallHandler(
            new ToolDeriver(array_values($this->router->getRoutes()), [], $this->router),
            $this->router,
            $roles,
            $tokens,
            proposals: new AgentProposalRepository($this->pdo),
            askFirst: new AskFirst($this->pdo),
        );
        $this->call->setWorkspaceGate($loader);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    /** @return iterable<string, array{0: string, 1: bool}> who asks, and whether for a list */
    public static function asks(): iterable
    {
        foreach (['app', 'agent'] as $who) {
            yield "{$who}, one call" => [$who, false];
            yield "{$who}, a list" => [$who, true];
        }
    }

    #[DataProvider('asks')]
    public function testWhereThePluginIsOffTheToolIsUnknown(string $who, bool $list): void
    {
        $this->activation->setEnabled(self::BAKERY, 'StockCounter', false);
        $this->activation->resetRequest();

        foreach ([true, false] as $may) {
            $this->mayCount = $may;
            try {
                $this->ask($who, $list);
                self::fail('it was asked for');
            } catch (McpException $e) {
                self::assertSame([ErrorCode::METHOD_NOT_FOUND, 'Unknown tool: wscounts_count'], [$e->getCode(), $e->getMessage()]);
            }
        }
        self::assertSame(0, $this->waiting());
    }

    #[DataProvider('asks')]
    public function testOncePaidAccessEndedItIsRefusedAsTheRouteRefusesIt(string $who, bool $list): void
    {
        $this->paid = false;
        $this->activation->resetRequest();
        $matched = $this->router->match(new Request('POST', $this->router->versionedPath('/api/wscounts/count')));
        self::assertNotNull($matched);
        $route = ($matched['handler'])(new Request('POST', '/api/wscounts/count'), []);
        self::assertSame(402, $route->getStatusCode());

        $answer = $this->ask($who, $list);
        self::assertTrue($answer['isError'] ?? false);
        self::assertSame($route->getBody(), $answer['content'][0]['text']);
        self::assertStringContainsString('plugin_read_only', $answer['content'][0]['text']);
        self::assertSame(0, $this->waiting());

        // Whoever may not make the change is told only that.
        $this->mayCount = false;
        try {
            $this->ask($who, $list);
            self::fail('it was answered');
        } catch (McpException $e) {
            self::assertSame(ErrorCode::FORBIDDEN, $e->getCode());
        }
    }

    #[DataProvider('asks')]
    public function testWhileThePluginIsOnItIsAskedFor(string $who, bool $list): void
    {
        $answer = $this->ask($who, $list);
        self::assertFalse($answer['isError'] ?? false, $answer['content'][0]['text']);
        self::assertSame(1, $this->waiting());
    }

    public function testReadingGoesOnOncePaidAccessEnded(): void
    {
        $this->paid = false;
        $this->activation->resetRequest();
        $this->caller = self::principal('app');

        $answer = ($this->call)(['name' => 'wscounts_total', 'arguments' => []], 'bearer');
        self::assertFalse($answer['isError'] ?? false, $answer['content'][0]['text']);
        self::assertSame(0, $this->waiting());
    }

    /** @return array<string, mixed> */
    private function ask(string $who, bool $list): array
    {
        $this->caller = self::principal($who);

        return $list
            ? $this->call->askForList($this->caller, 'wscounts_count', [['shelf' => 1], ['shelf' => 2]], ToolSurfaceRequest::fromParams([]))
            : ($this->call)(['name' => 'wscounts_count', 'arguments' => ['shelf' => 1]], 'bearer');
    }

    private static function principal(string $who): McpPrincipal
    {
        return $who === 'agent'
            ? new McpPrincipal(self::RANA, self::RANA, self::BAKERY, 'ai-agent', ['tools:call', 'grant:wscounts:use=ask'], 'oauth-agent:builder')
            : new McpPrincipal(self::RANA, self::RANA, self::BAKERY, 'oauth', ['tools:call'], 'oauth:token-1', clientId: 'claude');
    }

    private function waiting(): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM agent_proposals');
        $count->execute();

        return (int) $count->fetchColumn();
    }
}
