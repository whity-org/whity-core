<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ServiceAccounts;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Audit\AuditPresenter;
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
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Contribute\CorePermissionRequestsInterface;
use Whity\Sdk\Jobs\PluginActorRefused;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRolesInterface;

/**
 * WHIT-1592: a plugin's job writes as the plugin itself, on a real database.
 *
 * The plugin is a menu sync (Foodics-like). Its `menu-sync` role asks for
 * `catalogue:write` and `inventory:write`; nothing is granted until the
 * operator approves. Its job runs with no person behind it, as the worker
 * runs one: no actor, the job's name on the audit context.
 */
final class PluginActorRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER_TENANT = 2;
    private const OWNER = 11;

    private PDO $pdo;
    private PluginInterface $plugin;
    private HostListings $listings;
    private HostPluginActor $actor;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (" . self::OWNER . ", 'Amro Saleh', 'x', false, 0, 0, NOW(), NOW())"
        );
        // The owner holds everything the menu needs, as a person pressing the button would.
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (900, 'Owner here', '', 1, NOW())");
        foreach ([CorePermissions::CATALOGUE_WRITE, CorePermissions::INVENTORY_WRITE] as $permission) {
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 900, id, NOW() FROM permissions WHERE name = ?')->execute([$permission]);
        }
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (" . self::OWNER . ", 1, 900, 'active', NOW())");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->plugin = self::menuSync();
        PluginIdentity::bind($this->plugin, 'MenuSync');
        $seeder = new PluginRoleSeeder($this->pdo);
        $seeder->seed($this->plugin, self::TENANT);
        $seeder->seed($this->plugin, self::OTHER_TENANT);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);

        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $items = new ItemService($db, $workspace, new UnitCatalog($db, $workspace), static fn (int $t): string => 'USD');
        $hours = new OpeningHours($db, static fn (int $tenantId): \DateTimeZone => new \DateTimeZone('UTC'), []);
        $core = new Listings($db, $items, new Categories($db), new AddOns($db, $items), new ListingMedia($db, null), $hours, static fn (int $tenantId): array => []);
        $this->listings = new HostListings(
            $core,
            $db,
            static function (int $profileId, string $permission, int $tenantId) use ($roles): bool {
                RoleChecker::clearCache();

                return $roles->hasPermissionForProfile($profileId, $permission, $tenantId);
            },
        );
        $this->actor = new HostPluginActor($this->pdo, static fn (string $name): string => $name === 'MenuSync' ? 'Menu Sync' : $name);

        // The worker: a job, nobody signed in.
        TenantContext::setTenantId(self::TENANT);
        AuditContext::setJob('menusync:sync');
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
    }

    public function testAJobWritesAListingAsThePluginWithWhatTheOperatorGranted(): void
    {
        $this->approve(['catalogue:write', 'inventory:write']);

        $made = $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me));
        $changed = $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->update($made->id, ['price_minor' => 400], $me));

        self::assertSame(400, $changed->priceMinor);
        $by = $this->one(
            'SELECT p.display_name, p.auth_method FROM cat_listings l JOIN profiles p ON p.id = l.created_by_profile_id WHERE l.tenant_id = 1 AND l.id = ?',
            [$made->id]
        );
        self::assertSame(['display_name' => 'Menu Sync', 'auth_method' => 'service'], $by, 'the listing was made by the plugin, not a person');
        self::assertSame(1, (int) $this->one('SELECT COUNT(*) AS n FROM plugin_actors')['n'], 'one actor, made once and reused');
        self::assertSame(Actor::SYSTEM, AuditContext::getActor()->kind, 'after the work, nobody acts again');
        self::assertNull(AuditContext::getActorUserId());
    }

    public function testAWriteIsRefusedWhenTheOperatorDidNotGrantWhatItNeeds(): void
    {
        // Nothing granted yet: the plugin's role holds no catalogue:write.
        $this->refusedAs(CatalogueRejected::FORBIDDEN, fn () => $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me)));

        // Part of it: it may change the menu but not add the item behind a new listing.
        $this->approve(['catalogue:write']);
        $refused = $this->refusedAs(CatalogueRejected::FORBIDDEN, fn () => $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me)));
        self::assertSame('item_id', $refused->field);

        // Granted in the other workspace only: still refused here.
        (new PluginCoreGrants($this->pdo))->revoke('MenuSync', 'menu-sync', self::TENANT);
        $this->approve(['catalogue:write', 'inventory:write'], self::OTHER_TENANT);
        $this->refusedAs(CatalogueRejected::FORBIDDEN, fn () => $this->actor->act($this->plugin, 'menu-sync', fn (int $me) => $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me)));

        self::assertSame(0, (int) $this->one('SELECT COUNT(*) AS n FROM cat_listings')['n'], 'nothing was written');
        self::assertSame(Actor::SYSTEM, AuditContext::getActor()->kind, 'a refusal puts the actor back too');
    }

    public function testHistoryAndTheAuditShowThePluginNotAPerson(): void
    {
        $this->approve(['catalogue:write', 'inventory:write']);
        $logger = new AuditLogger($this->pdo, null, AuditOrigin::job());

        $id = $this->actor->act($this->plugin, 'menu-sync', function (int $me) use ($logger): int {
            $listing = $this->listings->create(['name' => 'Latte', 'price_minor' => 350], $me);
            // What a hook listener writes while the job runs, with a forged plugin name.
            $logger->record('catalogue.listing.created', ['target_type' => 'listing', 'target_id' => $listing->id, 'metadata' => ['_plugin' => 'someone-else']]);

            return $listing->id;
        });
        // And what the person who pressed the button writes afterwards, as today.
        AuditContext::set(self::OWNER, null);
        $logger->record('catalogue.listing.updated', ['target_type' => 'listing', 'target_id' => $id]);

        $stmt = $this->pdo->query('SELECT * FROM audit_log ORDER BY id');
        self::assertNotFalse($stmt);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        [$byPlugin, $byPerson] = $rows;
        self::assertSame(Actor::PLUGIN, $byPlugin['actor_kind']);
        self::assertSame('menusync', json_decode((string) $byPlugin['metadata'], true)[AuditOrigin::PLUGIN_METADATA_KEY], 'the writer names the plugin; a caller cannot');
        self::assertSame('menusync:sync', json_decode((string) $byPlugin['metadata'], true)[AuditOrigin::COMMAND_METADATA_KEY]);
        self::assertSame(Actor::PERSON, $byPerson['actor_kind']);
        self::assertSame(self::OWNER, (int) $byPerson['actor_user_id']);

        $shown = (new AuditPresenter($this->pdo))->present($rows);
        self::assertSame(['kind' => 'plugin', 'name' => 'Menu Sync', 'agent' => null, 'forPerson' => null], $shown[0]['actor']);
        self::assertSame(['kind' => 'person', 'name' => 'Amro Saleh', 'agent' => null, 'forPerson' => null], $shown[1]['actor']);
    }

    public function testACallAPersonStartsActsAsThatPersonAsBefore(): void
    {
        AuditContext::set(self::OWNER, null);
        $made = $this->listings->create(['name' => 'Tea', 'price_minor' => 200], self::OWNER);

        self::assertSame('Amro Saleh', $this->one('SELECT p.display_name FROM cat_listings l JOIN profiles p ON p.id = l.created_by_profile_id WHERE l.tenant_id = 1 AND l.id = ?', [$made->id])['display_name']);
        self::assertSame(0, (int) $this->one('SELECT COUNT(*) AS n FROM plugin_actors')['n']);
    }

    public function testThePluginActsOnlyWithARoleItCreatedInAWorkspaceAsAPluginLoaded(): void
    {
        // A role the plugin did not make, even one that holds everything.
        $this->refusal(PluginActorRefused::UNKNOWN_ROLE, fn () => $this->actor->act($this->plugin, 'Owner here', static fn (int $me): int => $me));
        $this->refusal(PluginActorRefused::UNKNOWN_ROLE, fn () => $this->actor->act($this->plugin, 'nobody', static fn (int $me): int => $me));
        // An object the loader never loaded, even with the same name.
        $this->refusal(PluginActorRefused::NOT_LOADED, fn () => $this->actor->act(self::menuSync(), 'menu-sync', static fn (int $me): int => $me));

        TenantContext::reset();
        $this->refusal(PluginActorRefused::NO_WORKSPACE, fn () => $this->actor->act($this->plugin, 'menu-sync', static fn (int $me): int => $me));
        self::assertSame(0, (int) $this->one('SELECT COUNT(*) AS n FROM plugin_actors')['n']);
    }

    public function testEachWorkspaceHasItsOwnActorAndItIsNobodyOnTheServiceAccountList(): void
    {
        $here = $this->actor->act($this->plugin, 'menu-sync', static fn (int $me): int => $me);
        TenantContext::reset();
        TenantContext::setTenantId(self::OTHER_TENANT);
        $there = $this->actor->act($this->plugin, 'menu-sync', static fn (int $me): int => $me);

        self::assertNotSame($here, $there);
        $membership = $this->one('SELECT COUNT(*) AS n, MIN(tenant_id) AS tenant_id, MIN(status) AS status FROM memberships WHERE profile_id = ?', [$here]);
        self::assertSame([1, self::TENANT, 'service'], [(int) $membership['n'], (int) $membership['tenant_id'], $membership['status']], 'one membership, in its own workspace, as a service account');
        self::assertSame([], (new ServiceAccounts($this->pdo))->list(self::TENANT), 'no API key acts as the plugin');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param list<string> $permissions */
    private function approve(array $permissions, int $tenantId = self::TENANT): void
    {
        (new PluginCoreGrants($this->pdo))->approve($this->plugin, 'menu-sync', $tenantId, self::OWNER, $permissions);
        RoleChecker::clearCache();
    }

    private function refusedAs(string $reason, callable $call): CatalogueRejected
    {
        try {
            $call();
        } catch (CatalogueRejected $e) {
            self::assertSame($reason, $e->reason);

            return $e;
        }
        self::fail("expected the catalogue to refuse ({$reason})");
    }

    private function refusal(string $reason, callable $call): void
    {
        try {
            $call();
            self::fail("expected a refusal ({$reason})");
        } catch (PluginActorRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function one(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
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
