<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Tenant\MemberSuspension;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Access is given back while somebody else changes the person's role, or
 * removes them (WHIT-2091): two connections to one database, one of them not
 * committed yet. SQLite lets one writer in at a time, so there is nothing to
 * prove there.
 */
final class GiveAccessBackPostgresTest extends TestCase
{
    private const MANAGER = 11;
    private const LINA = 12;

    private PDO $a;
    private PDO $b;
    private UsersApiHandler $people;

    /** @var list<string> */
    private array $said = [];

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        RoleChecker::clearCache();
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $this->b = new PDO(
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->b->exec('SET search_path TO "' . $at['schema'] . '", public');
        $this->b->exec("SET lock_timeout = '300ms'");

        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::MANAGER => 'Awss', self::LINA => 'Lina'] as $id => $name) {
            $this->a->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, NOW(), NOW())");
        }
        $this->role(101, [CorePermissions::USERS_READ, CorePermissions::USERS_WRITE, CorePermissions::CONTACTS_READ]);
        $this->role(102, [CorePermissions::CONTACTS_READ]);
        $this->role(103, [CorePermissions::CONTACTS_READ, CorePermissions::ROLES_MANAGE]);
        foreach ([self::MANAGER => 101, self::LINA => 102] as $id => $role) {
            $this->a->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at) VALUES ({$id}, 1, {$role}, 'active', 'member', true, NOW())");
        }
        SchemaFromMigrations::syncSequences($this->a);
        self::assertTrue((new MemberSuspension($this->a))->suspend(1, self::LINA));

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $b = $this->b;
        $hooks = new HookManager();
        $hooks->listen('user.access_given_back', function (): void {
            $this->said[] = 'given back';
        });
        $this->people = new UsersApiHandler($b, $hooks, null, new RoleGrantGuard(new RoleChecker(Database::withFactory(static fn (): PDO => $b), $registry)));
        MockRequestFactory::setTestTenant(1);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
    }

    /** Checked against the role they had, given the one they have now: that must not happen. */
    public function testARoleBeingChangedIsWaitedForAndThenChecked(): void
    {
        $this->a->beginTransaction();
        $this->a->exec('UPDATE memberships SET role_id = 103 WHERE profile_id = 12');

        self::assertSame(500, $this->giveBack(), 'it waits for the change, here for a third of a second');
        self::assertSame('suspended', $this->standing());

        $this->a->commit();
        self::assertSame(403, $this->giveBack(), 'the new role gives more than the manager holds');
        self::assertSame('suspended', $this->standing());
        self::assertSame([], $this->said);
    }

    /** The other way round: once their roles are read, a change waits until access is back. */
    public function testARoleCanNotChangeBetweenTheCheckAndTheGivingBack(): void
    {
        $this->a->beginTransaction();
        self::assertCount(1, (new MemberSuspension($this->a))->held(1, self::LINA));
        try {
            $this->b->exec('UPDATE memberships SET role_id = 103 WHERE profile_id = 12');
            self::fail('the role changed behind the check');
        } catch (\PDOException $e) {
            self::assertSame('55P03', $e->getCode(), $e->getMessage()); // lock_not_available
        }
    }

    public function testSomebodyRemovedMeanwhileIsNotSaidToBeBack(): void
    {
        $this->a->beginTransaction();
        $this->a->exec('DELETE FROM memberships WHERE profile_id = 12');
        // Not committed: the other connection still sees them, and waits.
        self::assertSame(500, $this->giveBack());
        $this->a->commit();

        self::assertSame([], (new MemberSuspension($this->b))->held(1, self::LINA));
        self::assertFalse((new MemberSuspension($this->b))->giveBack(1, self::LINA));
        self::assertSame(404, $this->giveBack());
        self::assertSame([], $this->said);
    }

    private function giveBack(): int
    {
        $user = (object) ['profile_id' => self::MANAGER, 'user_id' => self::MANAGER, 'active_tenant_id' => 1, 'tenant_id' => 1];
        $request = new Request('POST', '/api/users/12/give-access-back', [], '');
        $request->user = $user;

        return $this->people->giveAccessBack($request, ['id' => (string) self::LINA])->getStatusCode();
    }

    private function standing(): string
    {
        $row = $this->b->query('SELECT status FROM memberships WHERE profile_id = 12');
        self::assertNotFalse($row);

        return (string) $row->fetchColumn();
    }

    /** @param list<string> $permissions */
    private function role(int $id, array $permissions): void
    {
        $this->a->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES ({$id}, 'Role {$id}', '', 1, NOW())");
        foreach ($permissions as $permission) {
            $this->a->prepare('INSERT INTO permissions (name, description) SELECT ?, ? WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)')->execute([$permission, $permission, $permission]);
            $this->a->prepare('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }
    }
}
