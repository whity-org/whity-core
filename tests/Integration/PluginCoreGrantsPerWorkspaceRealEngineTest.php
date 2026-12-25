<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Sdk\Manifest\ManifestValidatorTest;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PluginCoreGrantsApiHandler;
use Whity\Api\PluginsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Catalogue\AddOns;
use Whity\Core\Catalogue\Categories;
use Whity\Core\Catalogue\HostListings;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Plugin\HostPluginActor;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Contribute\CorePermissionRequestsInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRolesInterface;

/**
 * WHIT-1592: an operator approves a core permission for a plugin's role per
 * workspace, also when the role is global, as the loader seeds it at boot.
 *
 * Before, approving the global role in workspace 1 was refused
 * (`role_not_found`), and the only approval that worked was for every
 * workspace: a `role_permissions` row on the global role. Now `--tenant 1`
 * approves it in workspace 1 only, and the plugin's job in workspace 2 is
 * still refused.
 */
final class PluginCoreGrantsPerWorkspaceRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    private const OPERATOR = 50;

    private PDO $pdo;
    private PluginInterface $plugin;
    private HostListings $listings;
    private HostPluginActor $actor;
    private ?string $dir = null;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        SchemaFromMigrations::syncSequences($this->pdo);

        // The plugin's role is global, as the loader seeds it at boot.
        $this->plugin = self::menuSync();
        PluginIdentity::bind($this->plugin, 'MenuSync');
        (new PluginRoleSeeder($this->pdo))->seed($this->plugin, PluginRoleSeeder::SYSTEM_TENANT_ID);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $items = new ItemService($db, $workspace, new UnitCatalog($db, $workspace), static fn (int $t): string => 'USD');
        $hours = new OpeningHours($db, static fn (int $t): \DateTimeZone => new \DateTimeZone('UTC'), []);
        $core = new Listings($db, $items, new Categories($db), new AddOns($db, $items), new ListingMedia($db, null), $hours, static fn (int $t): array => []);
        $this->listings = new HostListings(
            $core,
            $db,
            static function (int $profileId, string $permission, int $tenantId) use ($roles): bool {
                RoleChecker::clearCache();

                return $roles->hasPermissionForProfile($profileId, $permission, $tenantId);
            },
        );
        $this->actor = new HostPluginActor($this->pdo, static fn (string $name): string => 'Menu Sync');
        AuditContext::setJob('menusync:sync');
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
        if ($this->dir !== null) {
            $this->removeDirectory($this->dir);
        }
    }

    public function testTheRoleIsGlobalAsTheLoaderSeedsIt(): void
    {
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM roles WHERE name = 'menu-sync' AND tenant_id IS NULL AND plugin_key = 'MenuSync'"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM roles WHERE name = 'menu-sync' AND tenant_id IS NOT NULL"));
    }

    public function testApprovedInWorkspaceAItsJobWritesThereAndIsRefusedInWorkspaceB(): void
    {
        $approved = (new PluginCoreGrants($this->pdo))->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write', 'inventory:write']);
        self::assertSame(['catalogue:write', 'inventory:write'], $approved);
        self::assertSame(0, $this->rowCount(
            "SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.name = 'menu-sync' AND r.tenant_id IS NULL"
        ), 'nothing on the global role, which would hold in every workspace');

        $this->inWorkspace(self::A);
        $made = $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM cat_listings WHERE tenant_id = 1 AND id = ' . $made->id));

        $this->inWorkspace(self::B);
        $refused = null;
        try {
            $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me));
        } catch (\Throwable $e) {
            $refused = $e;
        }
        self::assertInstanceOf(CatalogueRejected::class, $refused, 'workspace B approved nothing, so the job is refused there');
        self::assertSame(CatalogueRejected::FORBIDDEN, $refused->reason);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM cat_listings WHERE tenant_id = 2'));

        $grants = new PluginCoreGrants($this->pdo);
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));
    }

    public function testRevokingOrTurningItOffInOneWorkspaceLeavesTheOther(): void
    {
        $grants = new PluginCoreGrants($this->pdo);
        $grants->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write']);
        $grants->approve($this->plugin, 'menu-sync', self::B, null, ['catalogue:write']);

        self::assertSame(['catalogue:write'], $grants->revoke('MenuSync', 'menu-sync', self::A));
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));

        $grants->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write']);
        (new CodePluginActivation($this->pdo))->setEnabled(self::A, 'MenuSync', false);
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B), 'only that workspace');
    }

    public function testTurningItOffForEverybodyEndsItInEveryWorkspaceAlsoWhenItIsNotLoaded(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_core_grants_off_' . uniqid();
        mkdir($this->dir, 0755, true);
        file_put_contents($this->dir . '/MenuSync.php', "<?php\n");
        $grants = new PluginCoreGrants($this->pdo);
        foreach ([self::A, self::B, 0] as $tenantId) {
            $grants->approve($this->plugin, 'menu-sync', $tenantId, null, ['catalogue:write']);
        }

        TenantContext::setTenantId(0);
        $off = (new PluginsApiHandler($this->dir, null, $this->pdo))->disable($this->req([]), ['name' => 'MenuSync']);

        self::assertSame(200, $off->getStatusCode(), (string) $off->getBody());
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM role_permissions WHERE granted_by_plugin = 'MenuSync'"));
    }

    public function testAFailedTakeBackIsFinishedBeforeANewApprovalAndNeverTakesIt(): void
    {
        $grants = new PluginCoreGrants($this->pdo);
        $grants->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write']);

        $this->pdo->exec('ALTER TABLE plugin_core_grants RENAME TO plugin_core_grants_away');
        try {
            $grants->removeEverywhere('MenuSync');
            self::fail('it says that it failed');
        } catch (\PDOException) {
        } finally {
            $this->pdo->exec('ALTER TABLE plugin_core_grants_away RENAME TO plugin_core_grants');
        }

        $grants->approve($this->plugin, 'menu-sync', self::B, null, ['catalogue:write']);
        $grants->finishRemovals();
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));
    }

    public function testLimitingWhoMayUseItEndsItWhereItIsOffNow(): void
    {
        $grants = new PluginCoreGrants($this->pdo);
        $grants->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write']);
        $grants->approve($this->plugin, 'menu-sync', self::B, null, ['catalogue:write']);
        $activation = new CodePluginActivation($this->pdo);
        $activation->setEnabled(self::A, 'MenuSync', true);

        $activation->setAccess('MenuSync', CodePluginActivation::CHOOSE);
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A), 'still on there');
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));

        $grants->approve($this->plugin, 'menu-sync', 0, null, ['catalogue:write']);
        $activation->setAccess('MenuSync', CodePluginActivation::OPERATOR);
        $activation->setAccess('MenuSync', CodePluginActivation::ALL);
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A), 'and it does not come back by itself');
        self::assertSame([], $grants->workspacesWithApprovals('MenuSync'));
    }

    public function testTheApiListsAndTakesBackWhileThePluginIsNotLoaded(): void
    {
        (new PluginCoreGrants($this->pdo))->approve($this->plugin, 'menu-sync', self::A, null, ['catalogue:write']);
        TenantContext::setTenantId(0);
        $handler = $this->api(loaded: false);
        $params = ['name' => 'MenuSync', 'role' => 'menu-sync'];

        $list = json_decode((string) $handler->list($this->req([], 'GET', '/api/plugins/MenuSync/core-grants'), $params)->getBody(), true)['data'];
        self::assertSame(
            [['tenant_id' => 1, 'workspace' => 'Example Bakery', 'role' => 'menu-sync', 'requested' => [], 'granted' => ['catalogue:write']]],
            $list['grants']
        );
        self::assertSame(404, $handler->approve($this->req(['tenant_id' => self::A]), $params)->getStatusCode(), 'approving needs the plugin');

        $revoked = $handler->revoke($this->req(['tenant_id' => self::A]), $params);
        self::assertSame(200, $revoked->getStatusCode(), (string) $revoked->getBody());
        self::assertSame(['catalogue:write'], json_decode((string) $revoked->getBody(), true)['data']['revoked']);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM plugin_core_grants'));
        self::assertSame(404, $handler->revoke($this->req(['tenant_id' => self::A]), $params)->getStatusCode(), 'nothing left under that name');
    }

    public function testAnApprovalForEveryWorkspaceStillHoldsEverywhere(): void
    {
        $grants = new PluginCoreGrants($this->pdo);
        self::assertSame(['catalogue:write'], $grants->approve($this->plugin, 'menu-sync', 0, null, ['catalogue:write']));

        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));
        self::assertSame([], $grants->revoke('MenuSync', 'menu-sync', self::A), 'taken back for every workspace only, with 0');
        self::assertTrue($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::A));
        self::assertSame(['catalogue:write'], $grants->revoke('MenuSync', 'menu-sync', 0));
        self::assertFalse($grants->isGranted('MenuSync', 'menu-sync', 'catalogue:write', self::B));
    }

    public function testTheApiApprovesTheGlobalRoleInTheWorkspaceItIsToldAndNeverByDefault(): void
    {
        TenantContext::setTenantId(0);
        $this->operatorHoldsCatalogueWrite();
        $handler = $this->api();
        $params = ['name' => 'MenuSync', 'role' => 'menu-sync'];

        $unsaid = $handler->approve($this->req(['permissions' => ['catalogue:write']]), $params);
        self::assertSame(422, $unsaid->getStatusCode());
        self::assertSame('workspace_required', json_decode((string) $unsaid->getBody(), true)['details']['reason'] ?? null);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM plugin_core_grants'), 'no approval for every workspace by default');

        $approved = $handler->approve($this->req(['tenant_id' => self::A, 'permissions' => ['catalogue:write']]), $params);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());
        self::assertSame(['catalogue:write'], json_decode((string) $approved->getBody(), true)['data']['granted']);

        $list = json_decode((string) $handler->list($this->req([], 'GET', '/api/plugins/MenuSync/core-grants?tenant_id=1'), ['name' => 'MenuSync'])->getBody(), true)['data'];
        self::assertSame(['tenant_id' => 1, 'workspace' => 'Example Bakery', 'role' => 'menu-sync', 'requested' => ['catalogue:write', 'inventory:write'], 'granted' => ['catalogue:write']], $list['grants'][0]);
        $other = json_decode((string) $handler->list($this->req([], 'GET', '/api/plugins/MenuSync/core-grants?tenant_id=2'), ['name' => 'MenuSync'])->getBody(), true)['data'];
        self::assertSame([], $other['grants'][0]['granted']);
    }

    public function testANewerVersionThatAddsARoleSeedsItWhenItLoads(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_role_upgrade_' . uniqid();
        $manifest = ManifestValidatorTest::bakeryManifest();
        unset($manifest['screens'], $manifest['dataTypes'], $manifest['tables'], $manifest['limits']);
        $manifest['plugin']['name'] = 'CakeUpgrade';
        $manifest['plugin']['version'] = '0.3.0';
        unset($manifest['roles']['shop_manager']);
        $this->writeManifestPlugin($manifest);
        $this->boot();
        self::assertSame(['baker'], $this->pluginRoles('CakeUpgrade'));

        $manifest['plugin']['version'] = '0.4.0';
        $manifest['roles']['shop_manager'] = ManifestValidatorTest::bakeryManifest()['roles']['shop_manager'];
        $this->writeManifestPlugin($manifest);
        $this->boot();
        self::assertSame(['baker', 'shop_manager'], $this->pluginRoles('CakeUpgrade'), 'the new version\'s role is seeded at the next boot');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function inWorkspace(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
        RoleChecker::clearCache();
    }

    private function rowCount(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<string> */
    private function pluginRoles(string $plugin): array
    {
        $stmt = $this->pdo->prepare('SELECT name FROM roles WHERE plugin_key = ? AND tenant_id IS NULL ORDER BY name');
        $stmt->execute([$plugin]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** One boot of the host: the loader loads the plugin and seeds its roles. */
    private function boot(): void
    {
        self::assertNotNull($this->dir);
        TenantContext::reset();
        $loader = new PluginLoader($this->dir, new Router(''), new PermissionRegistry(), new HookManager(), null, new PluginRoleSeeder($this->pdo));
        $loader->load();
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifestPlugin(array $manifest): void
    {
        self::assertNotNull($this->dir);
        $ns = 'MfUpgrade' . substr(md5($this->dir), 0, 8);
        $pluginDir = $this->dir . '/' . $ns;
        if (!is_dir($pluginDir)) {
            mkdir($pluginDir, 0755, true);
        }
        file_put_contents($pluginDir . '/' . $ns . 'Plugin.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nfinal class {$ns}Plugin extends \\Whity\\Sdk\\Manifest\\ManifestPlugin\n{\n}\n");
        file_put_contents($pluginDir . '/plugin.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function operatorHoldsCatalogueWrite(): void
    {
        $this->pdo->exec("INSERT INTO roles (name, description, tenant_id, created_at) VALUES ('operator', '', 0, NOW())");
        $roleId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, id, NOW() FROM permissions WHERE name = ?')
            ->execute([$roleId, 'catalogue:write']);
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (" . self::OPERATOR . ", 'Amro Saleh', 'x', false, 0, 0, NOW(), NOW())");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (" . self::OPERATOR . ", 0, {$roleId}, 'active', NOW())");
        RoleChecker::clearCache();
    }

    private function api(bool $loaded = true): PluginCoreGrantsApiHandler
    {
        $loader = new PluginLoader(sys_get_temp_dir() . '/whity_no_plugins_' . uniqid(), new Router(''), new PermissionRegistry(), new HookManager());
        (new \ReflectionProperty(PluginLoader::class, 'plugins'))->setValue($loader, $loaded ? [$this->plugin] : []);
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;

        return new PluginCoreGrantsApiHandler($this->pdo, $loader, new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry));
    }

    /** @param array<string, mixed> $body */
    private function req(array $body, string $method = 'POST', string $path = '/x'): Request
    {
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::OPERATOR];

        return $request;
    }

    private static function menuSync(): PluginInterface
    {
        return new class implements PluginInterface, PluginRolesInterface, CorePermissionRequestsInterface {
            public function getName(): string
            {
                return 'MenuSync';
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getRoutes(): array
            {
                return [];
            }

            public function getPermissions(): array
            {
                return [];
            }

            public function getHooks(): array
            {
                return [];
            }

            public function getMigrations(): array
            {
                return [];
            }

            public function getRoles(): array
            {
                return ['menu-sync' => ['description' => 'What the menu sync may change']];
            }

            public function getRolePermissions(): array
            {
                return [];
            }

            public function getCorePermissionRequests(): array
            {
                return ['menu-sync' => ['catalogue:write', 'inventory:write']];
            }
        };
    }
}
