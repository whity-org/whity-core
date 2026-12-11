<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Sdk\Manifest\ManifestValidatorTest;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Catalogue\AddOns;
use Whity\Core\Catalogue\Categories;
use Whity\Core\Catalogue\HostListings;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Plugin\HostPluginActor;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\PluginJobs;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Catalogue\Listings as SdkListings;
use Whity\Sdk\Jobs\PluginActor;
use Whity\Sdk\PluginNamespace;

/**
 * WHIT-1592: a job a `plugin.json` plugin declares writes as the plugin, in
 * the worker. `ManifestPlugin::getJobs()` hands the loaded plugin to a handler
 * whose constructor asks for it, so the handler can pass it to
 * `PluginActor::act()`; the plugin is loaded the way the shipped worker loads
 * it ({@see PluginJobs::register()}).
 */
final class ManifestJobActsAsPluginRealEngineTest extends TestCase
{
    private const TENANT = 1;

    private PDO $pdo;
    private string $dir;
    private string $name;
    private JobRepository $repo;
    private JobRunner $runner;
    private string $job;

    /** @var array<string, mixed> */
    private array $savedServices = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->dir = sys_get_temp_dir() . '/whity_manifest_actor_' . uniqid();
        mkdir($this->dir, 0755, true);
        $this->name = $this->writePlugin();

        $registry = new JobRegistry();
        $loader = PluginJobs::register($registry, $this->dir);
        self::assertNotNull($loader);
        $plugin = null;
        foreach ($loader->getPlugins() as $loaded) {
            if ($loaded->getName() === $this->name) {
                $plugin = $loaded;
            }
        }
        self::assertNotNull($plugin, 'the worker loaded the manifest plugin');
        (new PluginRoleSeeder($this->pdo))->seed($plugin, self::TENANT);
        $this->job = PluginNamespace::slug($this->name) . ':menu.sync';
        self::assertTrue($registry->has($this->job));

        $this->savedServices = $GLOBALS['whity_services'] ?? [];
        $pdo = $this->pdo;
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $permissions);
        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $items = new ItemService($db, $workspace, new UnitCatalog($db, $workspace), static fn (int $t): string => 'USD');
        $core = new Listings($db, $items, new Categories($db), new AddOns($db, $items), new ListingMedia($db, null), new OpeningHours($db, static fn (int $t): \DateTimeZone => new \DateTimeZone('UTC'), []), static fn (int $t): array => []);
        \Whity\register_service(SdkListings::class, new HostListings($core, $db, static fn (int $profileId, string $permission, int $tenantId): bool => $roles->hasPermissionForProfile($profileId, $permission, $tenantId)));
        \Whity\register_service(PluginActor::class, new HostPluginActor($this->pdo, static fn (string $name): string => 'Menu Sync'));

        $this->repo = new JobRepository($this->pdo);
        $this->runner = new JobRunner($this->repo, $registry);
    }

    protected function tearDown(): void
    {
        $GLOBALS['whity_services'] = $this->savedServices;
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            self::assertInstanceOf(\SplFileInfo::class, $item);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    public function testAManifestJobWritesAListingAsItsPluginInTheWorker(): void
    {
        $this->grant([CorePermissions::CATALOGUE_WRITE, CorePermissions::INVENTORY_WRITE]);

        $job = $this->runJob(['name' => 'Latte']);

        self::assertSame('completed', $job['status'], (string) json_encode($job));
        $by = $this->pdo->query(
            "SELECT p.display_name, p.auth_method FROM cat_listings l JOIN profiles p ON p.id = l.created_by_profile_id WHERE l.tenant_id = 1"
        );
        self::assertNotFalse($by);
        self::assertSame([['display_name' => 'Menu Sync', 'auth_method' => 'service']], $by->fetchAll(PDO::FETCH_ASSOC), 'the plugin wrote it, not a person');
    }

    public function testTheJobIsRefusedWhatThePluginsRoleWasNotGranted(): void
    {
        $this->grant([CorePermissions::CATALOGUE_WRITE]);

        $job = $this->runJob(['name' => 'Latte']);

        self::assertNotSame('completed', $job['status']);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM cat_listings'), 'nothing was written');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runJob(array $payload): array
    {
        $id = $this->repo->enqueue(self::TENANT, $this->job, $payload, ['retain_result' => true, 'max_attempts' => 1]);
        self::assertNotNull($id);
        self::assertTrue($this->runner->processNext());
        $job = $this->repo->find(self::TENANT, $id);
        self::assertIsArray($job);

        return $job;
    }

    private function rowCount(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    /**
     * What an operator granted the plugin's role here.
     *
     * @param list<string> $permissions
     */
    private function grant(array $permissions): void
    {
        foreach ($permissions as $permission) {
            $this->pdo->prepare(
                "INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT r.id, p.id, NOW() FROM roles r JOIN permissions p ON p.name = ?
                  WHERE r.name = 'menu_sync' AND r.tenant_id = 1"
            )->execute([$permission]);
        }
        RoleChecker::clearCache();
    }

    /** `<Ns>/<Ns>Plugin.php` with its job handler, and `plugin.json`. Returns the plugin's name. */
    private function writePlugin(): string
    {
        $ns = 'Mfa' . str_replace('.', '', uniqid('', true));
        mkdir($this->dir . '/' . $ns);
        file_put_contents($this->dir . "/{$ns}/{$ns}Plugin.php", <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

use Whity\\Sdk\\JobInterface;
use Whity\\Sdk\\PluginInterface;

final class {$ns}Plugin extends \\Whity\\Sdk\\Manifest\\ManifestPlugin
{
}

final class SyncMenu implements JobInterface
{
    public function __construct(private readonly PluginInterface \$plugin)
    {
    }

    public function handle(array \$payload): array
    {
        \$listings = \\Whity\\app(\\Whity\\Sdk\\Catalogue\\Listings::class);
        \$id = \\Whity\\app(\\Whity\\Sdk\\Jobs\\PluginActor::class)->act(\$this->plugin, 'menu_sync', static fn (int \$me): int => \$listings->create(['name' => \$payload['name'], 'price_minor' => 350], \$me)->id);

        return ['listing' => \$id];
    }
}
PHP);
        $manifest = ManifestValidatorTest::bakeryManifest();
        $manifest['plugin']['name'] = $ns;
        $manifest['permissions'] = [['slug' => strtolower($ns) . ':read', 'label' => ['en' => 'Read', 'ar' => 'قراءة']]];
        $manifest['roles'] = ['menu_sync' => ['label' => ['en' => 'Menu sync', 'ar' => 'مزامنة القائمة'], 'permissions' => [strtolower($ns) . ':read']]];
        $manifest['jobs'] = ['menu.sync' => ['class' => $ns . '\\SyncMenu']];
        unset($manifest['screens'], $manifest['dataTypes'], $manifest['tables'], $manifest['limits']);
        file_put_contents($this->dir . "/{$ns}/plugin.json", json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $ns;
    }
}
