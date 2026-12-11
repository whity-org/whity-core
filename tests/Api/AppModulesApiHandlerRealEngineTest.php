<?php

declare(strict_types=1);

namespace Tests\Api;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppModulesApiHandler;
use Whity\Api\FrontendFeaturesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1608: GET /api/v1/app-modules, the module contract the phone and
 * desktop apps share (whity-mobile ARCHITECTURE.md §5.10, whity-desktop
 * ADR 0004).
 *
 * Drives the real PluginLoader over on-disk fixture plugins and the real
 * frontend-features gate, so permission filtering, workspace activation and
 * block validation are the production ones. RoleChecker is a stub granting an
 * exact permission set.
 */
final class AppModulesApiHandlerRealEngineTest extends TestCase
{
    private static string $pluginDir;

    private PluginLoader $loader;

    private Router $router;

    public static function setUpBeforeClass(): void
    {
        self::$pluginDir = sys_get_temp_dir() . '/whity_appmod_' . uniqid();
        mkdir(self::$pluginDir . '/AppMod', 0755, true);
        mkdir(self::$pluginDir . '/AppQuiet', 0755, true);

        file_put_contents(self::$pluginDir . '/AppMod/Plugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace AppMod;

use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\JobInterface;
use Whity\Sdk\Jobs\PluginScheduledJobsInterface;
use Whity\Sdk\PluginDisplayNameInterface;
use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginJobsInterface;

final class Plugin implements PluginInterface, PluginFrontendInterface, PluginDisplayNameInterface, PluginScheduledJobsInterface, PluginJobsInterface
{
    public function getName(): string { return 'AppMod'; }
    public function getVersion(): string { return '2.3.0'; }
    public function getDisplayName(): array { return ['en' => 'Orders', 'ar' => 'الطلبات']; }
    public function getRoutes(): array
    {
        $ok = static fn (Request $r): Response => Response::json(['data' => []]);
        $route = static fn (string $method, string $path, string $permission): array => ['method' => $method, 'path' => $path, 'handler' => $ok, 'requiredRole' => null, 'requiredPermission' => $permission];

        return [
            $route('GET', '/api/appmod/orders', 'appmod:view'),
            $route('POST', '/api/appmod/refresh', 'appmod:run'),
            $route('POST', '/api/appmod/note', 'appmod:run'),
            $route('POST', '/api/appmod/orders/{id}/close', 'appmod:run'),
        ];
    }
    public function getPermissions(): array { return ['appmod:view', 'appmod:run', 'appmod:admin']; }
    public function getHooks(): array
    {
        return [
            'contacts.contact.created' => static fn (array $data): array => $data,
            'deals.deal.whatever' => static fn (array $data): array => $data,
        ];
    }
    public function getMigrations(): array { return []; }
    public function getScheduledJobs(): array { return ['orders.sync' => '0 * * * *']; }
    public function getJobs(): array
    {
        return ['orders.sync' => new class implements JobInterface {
            public function handle(array $payload): array { return []; }
        }];
    }
    public function getSubmittableJobs(): array { return []; }
    public function getFrontendFeatures(): array
    {
        return [
            [
                'id' => 'appmod-board',
                'label' => ['en' => 'Today', 'ar' => 'اليوم'],
                'screen' => 'blocks',
                'requiredPermission' => 'appmod:view',
                'icon' => 'box',
                'order' => 5,
                'blocks' => [
                    ['type' => 'section', 'title' => 'Today', 'children' => [
                        ['type' => 'text', 'value' => 'Orders for today.'],
                    ]],
                ],
            ],
            [
                'id' => 'appmod-refresh',
                'label' => 'Refresh orders',
                'screen' => 'action',
                'requiredPermission' => 'appmod:run',
                'action' => ['method' => 'POST', 'path' => '/api/appmod/refresh'],
            ],
            [
                'id' => 'appmod-note',
                'label' => 'Add a note',
                'screen' => 'action',
                'requiredPermission' => 'appmod:run',
                'order' => 9,
                'action' => ['method' => 'POST', 'path' => '/api/appmod/note', 'submitLabel' => 'Save note',
                             'fields' => [['name' => 'note', 'label' => 'Note', 'kind' => 'text', 'required' => true]]],
            ],
            [
                'id' => 'appmod-close',
                'label' => 'Close an order',
                'screen' => 'action',
                'requiredPermission' => 'appmod:run',
                'action' => ['method' => 'POST', 'path' => '/api/appmod/orders/{id}/close'],
            ],
            [
                'id' => 'appmod-console',
                'label' => 'Console',
                'screen' => 'custom',
                'requiredPermission' => 'appmod:admin',
            ],
        ];
    }
}
PHP);

        // Runs a job on a schedule and has nothing to open: not a module.
        file_put_contents(self::$pluginDir . '/AppQuiet/Plugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace AppQuiet;

use Whity\Sdk\JobInterface;
use Whity\Sdk\Jobs\PluginScheduledJobsInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginJobsInterface;

final class Plugin implements PluginInterface, PluginScheduledJobsInterface, PluginJobsInterface
{
    public function getName(): string { return 'AppQuiet'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return ['appquiet:view']; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getScheduledJobs(): array { return ['tidy' => '0 3 * * *']; }
    public function getJobs(): array
    {
        return ['tidy' => new class implements JobInterface {
            public function handle(array $payload): array { return []; }
        }];
    }
    public function getSubmittableJobs(): array { return []; }
}
PHP);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['AppMod', 'AppQuiet'] as $plugin) {
            @unlink(self::$pluginDir . '/' . $plugin . '/Plugin.php');
            @rmdir(self::$pluginDir . '/' . $plugin);
        }
        @rmdir(self::$pluginDir);
    }

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->router = new Router('');
        $this->loader = new PluginLoader(self::$pluginDir, $this->router, new PermissionRegistry(), new HookManager());
        $this->loader->load();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheModuleCarriesTheSharedContract(): void
    {
        TenantContext::setTenantId(1);

        $response = $this->handler(['appmod:view', 'appmod:run', 'appmod:admin', 'contacts:read', 'deals:read'])
            ->list($this->authedRequest(42));

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $modules = json_decode($response->getBody(), true)['data'];
        $this->assertSame(['AppMod'], array_column($modules, 'id'), 'A plugin with only a scheduled job is not a module');

        $module = $modules[0];
        $this->assertSame(['en' => 'Orders', 'ar' => 'الطلبات'], $module['names']);
        $this->assertSame('2.3.0', $module['version']);
        $this->assertSame(['plugin' => 'AppMod'], $module['requires']);
        $this->assertSame([['id' => 'orders.sync', 'cron' => '0 * * * *']], $module['jobs'], 'The job key as the plugin declares it');
        $this->assertSame(['contact.created'], $module['events']);

        $this->assertSame([[
            'id' => 'appmod-refresh',
            'names' => ['en' => 'Refresh orders'],
            'method' => 'POST',
            'path' => '/api/appmod/refresh',
            'permission' => 'appmod:run',
        ]], $module['actions'], 'An action with no fields runs with one tap');

        $byId = array_column($module['destinations'], null, 'id');
        $this->assertSame(['appmod-board', 'appmod-note', 'appmod-console'], array_keys($byId));

        $board = $byId['appmod-board'];
        $this->assertSame(['en' => 'Today', 'ar' => 'اليوم'], $board['names']);
        $this->assertSame('blocks', $board['kind']);
        $this->assertSame('box', $board['icon']);
        $this->assertSame(5, $board['order']);
        $this->assertSame('appmod:view', $board['permission']);
        $this->assertSame('section', $board['blocks'][0]['type']);

        $this->assertSame('action', $byId['appmod-note']['kind']);
        $this->assertSame([
            'method' => 'POST',
            'path' => '/api/appmod/note',
            'submitNames' => ['en' => 'Save note'],
            'fields' => [['name' => 'note', 'names' => ['en' => 'Note'], 'kind' => 'text', 'required' => true]],
        ], $byId['appmod-note']['action'], 'The form uses names and submitNames, never label or submitLabel');

        $this->assertSame('web', $byId['appmod-console']['kind']);
        $this->assertArrayNotHasKey('blocks', $byId['appmod-console']);
    }

    public function testScreensAndEventsFollowThePersonsPermissions(): void
    {
        TenantContext::setTenantId(1);

        $modules = $this->modules(['appmod:view']);

        $this->assertCount(1, $modules);
        $this->assertSame(['appmod-board'], array_column($modules[0]['destinations'], 'id'));
        $this->assertSame([], $modules[0]['actions']);
        $this->assertSame([], $modules[0]['events'], 'Without contacts:read the contact event is not theirs to see');
    }

    public function testAPersonWithNoScreenOfThePluginDoesNotSeeIt(): void
    {
        TenantContext::setTenantId(1);

        $this->assertSame([], $this->modules(['contacts:read']));
    }

    public function testAPluginOffForTheWorkspaceIsNotAModuleThere(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery'), (2, 'example-cafe')");
        $activation = new CodePluginActivation($pdo);
        $this->loader->setWorkspaceActivation($activation);
        $activation->setAccess('AppMod', CodePluginActivation::CHOOSE);
        $activation->setEnabled(1, 'AppMod', true);
        $activation->resetRequest();

        TenantContext::setTenantId(1);
        $this->assertSame(['AppMod'], array_column($this->modules(['appmod:view']), 'id'));

        TenantContext::reset();
        TenantContext::setTenantId(2);
        $this->assertSame([], $this->modules(['appmod:view']), 'Example Cafe has not turned it on');
    }

    public function testTheAnswerCarriesAnETagAndRevalidates(): void
    {
        TenantContext::setTenantId(1);
        $handler = $this->handler(['appmod:view']);

        $first = $handler->list($this->authedRequest(42));
        $etag = $first->getHeaders()['etag'] ?? null;
        $this->assertIsString($etag);
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $etag);
        $this->assertSame('private, no-cache', $first->getHeaders()['cache-control'] ?? null);

        $again = $this->authedRequest(42, ['If-None-Match' => $etag]);
        $notModified = $handler->list($again);
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame('', $notModified->getBody());
        $this->assertSame($etag, $notModified->getHeaders()['etag'] ?? null);

        $more = $this->handler(['appmod:view', 'appmod:run'])->list($again);
        $this->assertSame(200, $more->getStatusCode(), 'More permissions change the answer and its ETag');
        $this->assertNotSame($etag, $more->getHeaders()['etag'] ?? null);
    }

    public function testNoWorkspaceOrNobodySignedInIsRefused(): void
    {
        $this->assertSame(403, $this->handler(['appmod:view'])->list($this->authedRequest(42))->getStatusCode());

        TenantContext::setTenantId(1);
        $this->assertSame(403, $this->handler(['appmod:view'])->list(new Request('GET', '/api/app-modules'))->getStatusCode());
    }

    public function testAPlainLabelIsEnglishWhateverTheCallersLanguage(): void
    {
        TenantContext::setTenantId(1);
        $request = $this->authedRequest(42);
        $request->setAttribute(Request::ATTR_LANGUAGE, 'ar');

        $response = $this->handler(['appmod:view', 'appmod:run'])->list($request);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $module = json_decode($response->getBody(), true)['data'][0];

        $this->assertSame(['en' => 'Refresh orders'], $module['actions'][0]['names'], 'English text is never tagged as Arabic');
        $byId = array_column($module['destinations'], null, 'id');
        $this->assertSame(['en' => 'Add a note'], $byId['appmod-note']['names']);
        $this->assertSame(['en' => 'Note'], $byId['appmod-note']['action']['fields'][0]['names']);
        $this->assertSame(['en' => 'Save note'], $byId['appmod-note']['action']['submitNames']);
        $this->assertSame(['en' => 'Today', 'ar' => 'اليوم'], $byId['appmod-board']['names'], '{en, ar} keeps both');
        $this->assertSame(['en' => 'Orders', 'ar' => 'الطلبات'], $module['names']);
    }

    public function testAnActionIsServedOnlyOnThePluginsOwnRouteUnderItsPermission(): void
    {
        TenantContext::setTenantId(1);
        $namespace = $this->loader->namespaceOf('AppMod');
        $this->assertNotNull($namespace);
        $ok = static fn (): \Whity\Core\Response => \Whity\Core\Response::json(['data' => []]);

        // Neither action route is there: both actions, and the note screen, go.
        $bare = $this->modulesOn(new Router(''), ['appmod:view', 'appmod:run']);
        $this->assertSame([], $bare['actions']);
        $this->assertSame(['appmod-board'], array_column($bare['destinations'], 'id'));

        // The routes exist but under another permission, or not as the plugin's own.
        $wrong = new Router('');
        $wrong->register('POST', '/api/appmod/refresh', $ok, null, $namespace, 'appmod:view');
        $wrong->register('POST', '/api/appmod/note', $ok, null, 'Somebody\\Else\\', 'appmod:run');
        $mismatched = $this->modulesOn($wrong, ['appmod:view', 'appmod:run']);
        $this->assertSame([], $mismatched['actions']);
        $this->assertSame(['appmod-board'], array_column($mismatched['destinations'], 'id'));

        // The plugin's own routes under the screen's permission: both served.
        $right = $this->modulesOn($this->router, ['appmod:view', 'appmod:run']);
        $this->assertSame(['appmod-refresh'], array_column($right['actions'], 'id'));
        $this->assertContains('appmod-note', array_column($right['destinations'], 'id'));
    }

    public function testAnActionPathWithAPlaceholderIsLeftOut(): void
    {
        TenantContext::setTenantId(1);

        // The plugin owns the route and the permission matches, so the loader
        // and the web screen accept it; the apps cannot fill {id}.
        $served = json_decode($this->features(['appmod:run'])->list($this->authedRequest(42))->getBody(), true)['data'];
        $this->assertContains('appmod-close', array_column($served, 'id'), 'The loader keeps it for the web app');

        $module = $this->modulesOn($this->router, ['appmod:view', 'appmod:run']);
        $this->assertNotContains('appmod-close', array_column($module['actions'], 'id'));
        $this->assertNotContains('appmod-close', array_column($module['destinations'], 'id'));
        $this->assertSame(['appmod-refresh'], array_column($module['actions'], 'id'));
    }

    // ==================== helpers ====================

    /**
     * The AppMod module as served when the handler reads routes from `$router`.
     *
     * @param array<int, string> $granted
     * @return array<string, mixed>
     */
    private function modulesOn(Router $router, array $granted): array
    {
        $response = $this->handler($granted, $router)->list($this->authedRequest(42));
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $byId = array_column(json_decode($response->getBody(), true)['data'], null, 'id');
        $this->assertArrayHasKey('AppMod', $byId);

        return $byId['AppMod'];
    }

    /**
     * @param array<int, string> $granted
     * @return list<array<string, mixed>>
     */
    private function modules(array $granted): array
    {
        $response = $this->handler($granted)->list($this->authedRequest(42));
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /**
     * @param array<int, string> $granted the permissions the caller holds
     */
    private function handler(array $granted, ?Router $routes = null): AppModulesApiHandler
    {
        $roleChecker = $this->createStub(RoleChecker::class);
        $roleChecker->method('hasPermissionForProfile')
            ->willReturnCallback(
                static fn (int $userId, string $permission, int $tenantId): bool => in_array($permission, $granted, true)
            );

        return new AppModulesApiHandler(
            new FrontendFeaturesApiHandler($this->loader, $roleChecker, $this->router, $this->labels()),
            $this->loader,
            $roleChecker,
            $routes ?? $this->router,
        );
    }

    /**
     * The frontend-features gate alone, for the same caller.
     *
     * @param array<int, string> $granted
     */
    private function features(array $granted): FrontendFeaturesApiHandler
    {
        $roleChecker = $this->createStub(RoleChecker::class);
        $roleChecker->method('hasPermissionForProfile')
            ->willReturnCallback(
                static fn (int $userId, string $permission, int $tenantId): bool => in_array($permission, $granted, true)
            );

        return new FrontendFeaturesApiHandler($this->loader, $roleChecker, $this->router, $this->labels());
    }

    private function labels(): ServerLabels
    {
        $pdo = new \PDO('sqlite::memory:');

        return new ServerLabels(new LanguageRegistry(
            new LanguageRepository($pdo),
            new TranslationRepository($pdo),
            new StaticTenantContextAdapter(),
        ));
    }

    /** @param array<string, string> $headers */
    private function authedRequest(int $userId, array $headers = []): Request
    {
        $request = new Request('GET', '/api/app-modules', $headers);
        $request->user = (object) ['profile_id' => $userId];

        return $request;
    }
}
