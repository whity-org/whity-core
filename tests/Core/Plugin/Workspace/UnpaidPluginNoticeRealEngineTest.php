<?php

declare(strict_types=1);

namespace Tests\Core\Plugin\Workspace;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FrontendFeaturesApiHandler;
use Whity\Api\UnpaidFeatureApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\Plugin\Workspace\UnpaidPluginNotice;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;

/**
 * WHIT-1960: reaching for a paid plugin that is off because it is not paid for
 * says so, to a person and to an AI app, in one sentence. Everything else that
 * isn't there stays unknown.
 */
final class UnpaidPluginNoticeRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const OWNER = 10;
    private const HELPER = 11;
    private const PAYER = 12;
    private const CUSTOMER = 13;
    private const LEARNER = 14;
    private const STRANGER = 15;

    private static string $dir;

    private PDO $pdo;
    private CodePluginActivation $activation;
    private PluginLoader $loader;
    private UnpaidPluginNotice $notice;
    private ToolsCallHandler $call;
    private ToolsListHandler $list;
    private McpPrincipal $caller;
    private bool $paid = false;
    private ?string $taken = null;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_ws_unpaid_' . uniqid();
        mkdir(self::$dir . '/WsStock', 0755, true);
        file_put_contents(self::$dir . '/WsStock/Plugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace WsStock;

use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginAccessInterface;
use Whity\Sdk\PluginDisplayNameInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginMcpToolsInterface;

final class Plugin implements PluginInterface, PluginAccessInterface, PluginDisplayNameInterface, PluginFrontendInterface, PluginMcpToolsInterface
{
    public function getName(): string { return 'WsStock'; }
    public function getDisplayName(): array { return ['en' => 'Stock counts', 'ar' => 'جرد المخزون']; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return ['wsstock:use']; }
    public function getHooks(): array { return []; }
    public function getRoutes(): array
    {
        return [['method' => 'POST', 'path' => '/api/wsstock/count', 'handler' => static fn (Request $r): Response => Response::json(['data' => ['counted' => true]]), 'requiredRole' => null, 'requiredPermission' => 'wsstock:use', 'schema' => ['summary' => 'Count the stock', 'request' => ['type' => 'object'], 'operationId' => 'wsstock_count']]];
    }
    public function getFrontendFeatures(): array
    {
        return [['id' => 'wsstock-count', 'label' => 'Count', 'screen' => 'action', 'action' => ['method' => 'POST', 'path' => '/api/wsstock/count', 'fields' => []], 'requiredPermission' => 'wsstock:use']];
    }
    public function getMcpTools(): array
    {
        return [['name' => 'ws_stock_total', 'description' => 'The total.', 'inputSchema' => ['type' => 'object'], 'requiredPermission' => 'wsstock:use', 'handler' => static fn (): array => ['total' => 3]]];
    }
    public function suppressesDerivedMcpTools(): bool { return false; }
    public function getAccess(): ?array { return ['entitlement' => 'wsstock.access', 'product' => 'plugin.ws-stock', 'trialDays' => 14]; }
}
PHP);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/WsStock/Plugin.php');
        @rmdir(self::$dir . '/WsStock');
        @rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, tenant_id, name, private_set_by) VALUES (900, 1, 'Unpaid staff', NULL), (901, 1, 'Unpaid learner', 'operator')");
        foreach ([self::OWNER, self::HELPER, self::PAYER, self::CUSTOMER, self::LEARNER, self::STRANGER] as $id) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch) VALUES ({$id}, 'Person {$id}', 'x', FALSE, 0, 0)");
        }
        foreach ([[self::OWNER, 900, 'member'], [self::HELPER, 900, 'member'], [self::PAYER, 900, 'member'], [self::CUSTOMER, 900, 'customer'], [self::LEARNER, 901, 'member']] as [$id, $role, $kind]) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind) VALUES ({$id}, 1, {$role}, 'active', '{$kind}')");
        }
        TenantContext::setTenantId(self::BAKERY);

        $router = new Router();
        $this->activation = new CodePluginActivation($this->pdo);
        $this->loader = new PluginLoader(self::$dir, $router, new PermissionRegistry(), new HookManager());
        $this->loader->setWorkspaceActivation($this->activation);
        $this->loader->load();
        $this->activation->usePaidAccess(fn (): array => $this->loader->getPaidAccess());
        $this->activation->useEntitlements(fn (): bool => $this->paid);
        $this->activation->setAccess('WsStock', CodePluginActivation::CHOOSE);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(
            fn (int $profile, string $permission): bool => match ($permission) {
                CorePermissions::BILLING_PAY => in_array($profile, [self::OWNER, self::PAYER], true),
                CorePermissions::PLUGINS_READ, CorePermissions::PLUGINS_ENABLE => $profile !== self::HELPER && $permission !== $this->taken,
                default => true,
            },
        );
        $this->notice = new UnpaidPluginNotice($this->loader, $this->activation, $roles, $this->pdo);

        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);
        $this->caller = $this->principal(self::OWNER);
        $tools = new AuthoredToolRegistry();
        $this->loader->collectMcpTools($tools);
        $deriver = new ToolDeriver(array_values($router->getRoutes()), [], $router);
        $this->call = new ToolsCallHandler($deriver, $router, $roles, $tokens, authoredTools: $tools);
        $this->call->setWorkspaceGate($this->loader);
        $this->call->setUnpaidPluginNotice($this->notice);
        $this->list = new ToolsListHandler($deriver, $roles, $tokens, $tools);
        $this->list->setWorkspaceGate($this->loader);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testWhileATrialIsLeftItSaysItCanBeTriedFree(): void
    {
        $this->assertSame(
            ['plugin' => 'Stock counts', 'message' => 'Stock counts is a paid plugin, and it is off in this workspace. You can try it free in Settings › Plugins.', 'mayTurnOn' => true],
            $this->told(self::OWNER, 'en'),
        );
        $helper = $this->told(self::HELPER, 'en');
        $this->assertFalse($helper['mayTurnOn']);
        $this->assertStringContainsString('It can be tried free: ask an admin', $helper['message']);

        $arabic = $this->told(self::HELPER, 'ar');
        $this->assertSame('جرد المخزون', $arabic['plugin']);
        $this->assertStringContainsString('يمكن تجربتها مجاناً: اطلب من أحد مسؤولي', $arabic['message']);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]/', $arabic['message']);
    }

    public function testOnceTheTrialIsUsedItSaysWhoCanBuyIt(): void
    {
        $this->useUpTheTrial();
        $this->assertStringEndsWith('You can buy it in Settings › Plugins.', $this->told(self::OWNER, 'en')['message']);
        $this->assertStringEndsWith('يمكنك شراؤها من الإعدادات › الإضافات.', $this->told(self::OWNER, 'ar')['message']);
        $helper = $this->told(self::HELPER, 'en');
        $this->assertFalse($helper['mayTurnOn']);
        $this->assertStringEndsWith('Ask an admin of this workspace to buy it in Settings › Plugins.', $helper['message']);
    }

    /** The screens stay open to read, and each says why nothing can be saved (WHIT-1127). */
    public function testAnEndedPlanIsToldOnThePluginsOwnScreens(): void
    {
        $request = new Request('GET', '/api/frontend/features');
        $access = function (int $profile = self::OWNER) use ($request): ?array {
            $request->user = (object) ['profile_id' => $profile];
            $this->activation->resetRequest();
            $roles = $this->createStub(RoleChecker::class);
            $roles->method('hasPermissionForProfile')->willReturn(true);
            $answer = (new FrontendFeaturesApiHandler($this->loader, $roles, new Router(), new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter())), worksHere: $this->notice->worksHere(...)))
                ->list($request);
            $features = array_column(json_decode($answer->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'], null, 'id');
            $this->assertArrayHasKey('wsstock-count', $features);
            return $features['wsstock-count']['pluginAccess'] ?? null;
        };
        $this->paid = true;
        $this->activation->setEnabled(self::BAKERY, 'WsStock', true);
        $this->assertNull($access(), 'nothing to say while it is paid for');

        $this->paid = false;
        $this->activation->markLapsed(self::BAKERY, 'plugin.ws-stock', true);
        $grace = $access();
        $this->assertIsArray($grace);
        $this->assertSame(['on', 'grace'], [$grace['state'], $grace['reason']]);
        $this->assertNotNull($grace['graceUntil']);

        $this->activation = new CodePluginActivation($this->pdo, static fn (): int => time() + 8 * 86400);
        $this->activation->usePaidAccess(fn (): array => $this->loader->getPaidAccess());
        $this->activation->useEntitlements(static fn (): bool => false);
        $this->loader->setWorkspaceActivation($this->activation);
        $ended = $access();
        $this->assertIsArray($ended);
        $this->assertSame(['read_only', 'lapsed'], [$ended['state'], $ended['reason']]);
        foreach ([self::CUSTOMER, self::LEARNER, self::STRANGER] as $profile) {
            $this->assertNull($access($profile), 'what the workspace pays for is not theirs to know');
        }

        // Somebody who works in two workspaces, one with an ended plan and one that pays.
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (2, 'example-florist')");
        $this->pdo->exec("INSERT INTO roles (id, tenant_id, name) VALUES (902, 2, 'Florist staff')");
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind) VALUES (' . self::OWNER . ", 2, 902, 'active', 'member')");
        $this->activation->useEntitlements(static fn (int $workspace): bool => $workspace === 2);
        $this->activation->setEnabled(2, 'WsStock', true);
        TenantContext::reset();
        TenantContext::setTenantId(2);
        $this->assertNull($access(), 'one workspace never hears about the plan of another');
        $this->assertNull($access(self::HELPER), 'nor does somebody who works only in the other one');
        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        $this->assertSame('read_only', $access()['state'] ?? null, 'and it is still told where it is true');
    }

    /** Without a signed-in person there is no list at all, so no word about a plan. */
    public function testAVisitorIsToldNothing(): void
    {
        $this->paid = true;
        $this->activation->setEnabled(self::BAKERY, 'WsStock', true);
        $this->paid = false;
        $this->activation->markLapsed(self::BAKERY, 'plugin.ws-stock', true);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $handler = new FrontendFeaturesApiHandler($this->loader, $roles, new Router(), new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter())), worksHere: $this->notice->worksHere(...));
        $answer = $handler->list(new Request('GET', '/api/frontend/features'));
        $this->assertSame(403, $answer->getStatusCode());
        $this->assertStringNotContainsString('pluginAccess', $answer->getBody());
    }

    /** Paying is not enough: the page must open for them, and turning a plugin on must be theirs to do. */
    public function testWhoeverCannotOpenThePageOrTurnItOnIsNotSentThere(): void
    {
        foreach ([false, true] as $trialUsed) {
            if ($trialUsed) {
                $this->useUpTheTrial();
            }
            foreach ([CorePermissions::PLUGINS_READ, CorePermissions::PLUGINS_ENABLE] as $permission) {
                $this->taken = $permission;
                $this->assertFalse($this->told(self::PAYER, 'en')['mayTurnOn'], $permission);
            }
            $this->taken = null;
            $this->assertTrue($this->told(self::PAYER, 'en')['mayTurnOn']);
        }
    }

    /** What the workspace pays for is not for its customers, its learners or somebody from elsewhere. */
    public function testWhoeverDoesNotWorkHereReadsTheOldText(): void
    {
        foreach ([self::CUSTOMER, self::LEARNER, self::STRANGER] as $profile) {
            $this->assertNull($this->notice->forFeature('wsstock-count', self::BAKERY, $profile, 'en'));
            $this->caller = $this->principal($profile);
            $this->assertUnknown('ws_stock_total');
        }
    }

    /** Both kinds of tool: one made from a route, and one the plugin wrote. */
    public function testAnAiAppReadsTheSameSentenceAsARefusalAndNothingRuns(): void
    {
        foreach (['wsstock_count', 'ws_stock_total'] as $tool) {
            $answer = $this->call($tool);
            $this->assertTrue($answer['isError'] ?? null, $tool);
            $this->assertSame($this->told(self::OWNER, 'en')['message'], $answer['content'][0]['text']);
            $this->assertStringContainsString('do not call it again', $answer['content'][1]['text']);
        }
        $this->assertSame([], array_filter($this->names(), static fn (string $n): bool => str_starts_with($n, 'ws')), 'an off plugin still lists no tools');
    }

    public function testAnUnknownNameStaysUnknown(): void
    {
        $this->assertUnknown('wsstock_nothing');
        $this->assertNull($this->notice->forFeature('nothing', self::BAKERY, self::OWNER, 'en'));
    }

    public function testAPluginTheOperatorKeepsBackIsNotNamed(): void
    {
        $this->activation->setAccess('WsStock', CodePluginActivation::OPERATOR);
        $this->assertUnknown('ws_stock_total');
        $this->assertNull($this->notice->forFeature('wsstock-count', self::BAKERY, self::OWNER, 'en'));
    }

    /** Paid for and switched off by the workspace: that was their choice, not a bill. */
    public function testAPaidPluginTheWorkspaceSwitchedOffIsNotCalledUnpaid(): void
    {
        $this->paid = true;
        $this->assertUnknown('ws_stock_total');
        $this->assertNull($this->notice->forFeature('wsstock-count', self::BAKERY, self::OWNER, 'en'));
    }

    public function testWhereItIsOnItsToolsRun(): void
    {
        $this->paid = true;
        $this->activation->setEnabled(self::BAKERY, 'WsStock', true);
        $this->assertStringContainsString('3', $this->call('ws_stock_total')['content'][0]['text']);
        $this->assertNull($this->notice->forFeature('wsstock-count', self::BAKERY, self::OWNER, 'en'));
    }

    public function testATokenKeptToOtherToolsetsIsNotTold(): void
    {
        $this->caller = $this->principal(self::OWNER, ['tools:call', 'toolset:core.people']);
        $this->assertUnknown('ws_stock_total');
    }

    public function testTheScreenAsksForItAndNeedsAPerson(): void
    {
        $handler = new UnpaidFeatureApiHandler($this->notice, new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter()), 'ar'));
        $request = new Request('GET', '/api/frontend/features/wsstock-count/unpaid');
        $this->assertSame(403, $handler->show($request, ['id' => 'wsstock-count'])->getStatusCode());

        $request->user = (object) ['profile_id' => self::OWNER];
        $data = json_decode($handler->show($request, ['id' => 'wsstock-count'])->getBody(), true);
        $this->assertSame('جرد المخزون', $data['data']['plugin'] ?? null);
        $this->assertSame(['data' => null], json_decode($handler->show($request, ['id' => 'nothing'])->getBody(), true));
    }

    private function useUpTheTrial(): void
    {
        $this->assertTrue($this->activation->startTrial(self::BAKERY, 'WsStock'));
        $this->pdo->exec("UPDATE tenant_code_plugins SET trial_ends_at = '2020-01-01 00:00:00'");
        $this->activation->setEnabled(self::BAKERY, 'WsStock', false);
        $this->activation->resetRequest();
    }

    /** @return array{plugin: string, message: string, mayTurnOn: bool} */
    private function told(int $profile, string $language): array
    {
        $notice = $this->notice->forFeature('wsstock-count', self::BAKERY, $profile, $language);
        $this->assertNotNull($notice);

        return $notice;
    }

    /** @param list<string> $scope */
    private function principal(int $profile, array $scope = ['tools:call']): McpPrincipal
    {
        return new McpPrincipal($profile, $profile, self::BAKERY, 'mcp-token', $scope, 'token');
    }

    /** @return array{content: list<array{type: string, text: string}>, isError?: bool} */
    private function call(string $tool): array
    {
        /** @var array{content: list<array{type: string, text: string}>, isError?: bool} */
        return ($this->call)(['name' => $tool, 'arguments' => []], 'token');
    }

    private function assertUnknown(string $tool): void
    {
        try {
            $this->call($tool);
            $this->fail("{$tool} answered");
        } catch (McpException $e) {
            $this->assertSame([ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$tool}"], [$e->errorCode, $e->getMessage()]);
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(static fn (array $t): string => (string) $t['name'], $this->list->listFor($this->caller, self::BAKERY));
    }
}
