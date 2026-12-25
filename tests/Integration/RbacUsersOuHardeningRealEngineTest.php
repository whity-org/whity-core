<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\OusApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Database\Database;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Delegation\DelegationService;
use Whity\Core\Hooks\HookManager;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;

/**
 * Real-engine security regression tests for PR A:
 * - #2650: Secondary OU membership escalation & secondary role removal outranking
 * - #2651: Workspace owner / higher-privileged admin takeover via PATCH/DELETE /api/users/{id}
 * - #2661: Delegation laundering prevention in RoleGrantGuard (wired with baseRoleChecker)
 * - #2681: OU re-parenting cache invalidation & DELETE /api/ous/{ouId}/roles/{roleId} outranking
 */
final class RbacUsersOuHardeningRealEngineTest extends TestCase
{
    private PDO $pdo;
    private Database $db;
    private PermissionRegistry $registry;
    private RoleChecker $baseRoleChecker;
    private RoleChecker $roleChecker;
    private RoleGrantGuard $grantGuard;
    private HookManager $hooks;
    private int $tenantId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $pdo = $this->pdo;
        $this->db = Database::withFactory(static fn (): PDO => $pdo);
        $this->registry = new PermissionRegistry();
        $this->registry->registerCorePermissions();

        $this->baseRoleChecker = new RoleChecker($this->db, $this->registry);
        $delegations = new DelegationService(
            new DelegationRepository($this->pdo),
            $this->baseRoleChecker,
            $this->registry
        );
        $this->roleChecker = new RoleChecker($this->db, $this->registry, null, $delegations);
        $this->grantGuard = new RoleGrantGuard($this->baseRoleChecker);
        $this->hooks = new HookManager();

        $this->tenantId = $this->insertTenant();
        TenantContext::setTenantId($this->tenantId);
        RoleChecker::clearCache();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    public function testSecondaryMembershipRefusesPrivilegedOuAndOutrankedRemoval(): void
    {
        $peopleMgrRole = $this->insertRole('people_mgr', [CorePermissions::USERS_READ, CorePermissions::USERS_WRITE]);
        $adminRole = $this->insertRole('ws_admin', [
            CorePermissions::USERS_READ,
            CorePermissions::USERS_WRITE,
            CorePermissions::ROLES_MANAGE,
            CorePermissions::SETTINGS_WRITE,
        ]);

        $privOu = $this->insertOu('Executive', null);
        $this->assignRoleToOu($privOu, $adminRole);

        $mgrId = $this->insertUser('mgr@example.test', $peopleMgrRole);
        $adminId = $this->insertUser('admin@example.test', $peopleMgrRole);
        $secondaryAdminMembership = $this->insertMembership($adminId, $adminRole, null, false);

        $handler = new UsersApiHandler($this->pdo, $this->hooks, null, $this->grantGuard);

        // #2650: People manager cannot attach themselves to a privileged OU via secondary membership.
        $req = $this->authedRequest('POST', "/api/users/{$mgrId}/memberships", $mgrId, [
            'role_id' => $peopleMgrRole,
            'ou_id' => $privOu,
        ]);
        $res = $handler->addMembership($req, ['id' => (string) $mgrId]);
        self::assertSame(403, $res->getStatusCode());

        // #2650: People manager cannot strip an admin's secondary admin membership.
        $delReq = $this->authedRequest('DELETE', "/api/users/{$adminId}/memberships/{$secondaryAdminMembership}", $mgrId);
        $delRes = $handler->removeMembership($delReq, [
            'id' => (string) $adminId,
            'membershipId' => (string) $secondaryAdminMembership,
        ]);
        self::assertSame(403, $delRes->getStatusCode());
    }

    public function testUpdateAndDeleteRefuseOutrankedAdminAndWorkspaceOwnerTakeover(): void
    {
        $peopleMgrRole = $this->insertRole('people_mgr', [CorePermissions::USERS_READ, CorePermissions::USERS_WRITE]);
        $adminRole = $this->insertRole('ws_admin', [
            CorePermissions::USERS_READ,
            CorePermissions::USERS_WRITE,
            CorePermissions::ROLES_MANAGE,
            CorePermissions::SETTINGS_WRITE,
        ]);

        $mgrId = $this->insertUser('mgr2@example.test', $peopleMgrRole);
        $adminId = $this->insertUser('admin2@example.test', $adminRole);
        $ownerId = $this->insertUser('owner2@example.test', $adminRole);
        $subordinateId = $this->insertUser('sub2@example.test', $peopleMgrRole);

        $this->pdo->prepare('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (?, ?)')
            ->execute([$this->tenantId, $ownerId]);

        $handler = new UsersApiHandler($this->pdo, $this->hooks, null, $this->grantGuard);

        // #2651: People manager cannot overwrite higher-privileged admin's password, email, or status.
        foreach ([
            ['password' => 'NewStr0ng!Pass#2026'],
            ['email' => 'hijacked-admin@example.test'],
            ['accountStatus' => 'inactive'],
        ] as $payload) {
            $req = $this->authedRequest('PATCH', "/api/users/{$adminId}", $mgrId, $payload);
            $res = $handler->update($req, ['id' => (string) $adminId]);
            self::assertSame(403, $res->getStatusCode(), 'Expected 403 for payload: ' . json_encode($payload));
        }

        // #2651: People manager cannot delete higher-privileged non-owner admin.
        $delRes = $handler->delete(
            $this->authedRequest('DELETE', "/api/users/{$adminId}", $mgrId),
            ['id' => (string) $adminId]
        );
        self::assertSame(403, $delRes->getStatusCode());

        // #2651: Non-owner admin cannot overwrite Workspace Owner's password.
        $ownerRes = $handler->update(
            $this->authedRequest('PATCH', "/api/users/{$ownerId}", $adminId, ['password' => 'OwnerTake0ver!2026']),
            ['id' => (string) $ownerId]
        );
        self::assertSame(403, $ownerRes->getStatusCode());

        // Legitimate admin email change on subordinate normalizes email and clears verified flag.
        $okRes = $handler->update(
            $this->authedRequest('PATCH', "/api/users/{$subordinateId}", $adminId, ['email' => '  Updated.Sub@Example.Test ']),
            ['id' => (string) $subordinateId]
        );
        self::assertSame(200, $okRes->getStatusCode());
        $emailRow = $this->pdo->prepare('SELECT email, verified FROM profile_emails WHERE profile_id = ? AND is_primary = true');
        $emailRow->execute([$subordinateId]);
        $row = $emailRow->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('updated.sub@example.test', $row['email']);
        self::assertFalse((bool) $row['verified']);
    }

    public function testRoleGrantGuardCannotLaunderTemporaryDelegation(): void
    {
        $mgrRole = $this->insertRole('role_mgr', [CorePermissions::ROLES_MANAGE]);
        $adminRole = $this->insertRole('full_admin', [CorePermissions::ROLES_MANAGE, CorePermissions::SETTINGS_WRITE]);

        $mgrId = $this->insertUser('delegatee@example.test', $mgrRole);
        $adminId = $this->insertUser('grantor@example.test', $adminRole);

        // Admin delegates settings:write temporarily to mgrId.
        $delegations = new DelegationService(
            new DelegationRepository($this->pdo),
            $this->baseRoleChecker,
            $this->registry
        );
        $delegations->delegate(
            $this->tenantId,
            $adminId,
            'profile',
            $mgrId,
            [CorePermissions::SETTINGS_WRITE],
            null,
            gmdate('Y-m-d H:i:s', time() + 3600)
        );
        RoleChecker::clearCache();

        // Runtime enforcement checker DOES see the delegated permission...
        self::assertTrue($this->roleChecker->hasPermissionForProfile($mgrId, CorePermissions::SETTINGS_WRITE, $this->tenantId));

        // ...but RoleGrantGuard wired with $baseRoleChecker MUST refuse granting it permanently (#2661).
        $missing = $this->grantGuard->notHeld($mgrId, $this->tenantId, [CorePermissions::SETTINGS_WRITE]);
        self::assertSame([CorePermissions::SETTINGS_WRITE], $missing);

        // ...and so does a guard built from the checker the routes use, which is
        // how invitations, bulk role changes and resource grants build theirs.
        $fromRoutes = new RoleGrantGuard($this->roleChecker);
        self::assertSame([CorePermissions::SETTINGS_WRITE], $fromRoutes->notHeld($mgrId, $this->tenantId, [CorePermissions::SETTINGS_WRITE]));
        self::assertTrue($this->roleChecker->hasPermissionForProfile($mgrId, CorePermissions::SETTINGS_WRITE, $this->tenantId), 'the person keeps using it');
    }

    public function testOuRemoveRoleRefusesOutrankedAndReparentingClearsCache(): void
    {
        $ouAssignRole = $this->insertRole('ou_assigner', [CorePermissions::OUS_WRITE, CorePermissions::OUS_ASSIGN]);
        $adminRole = $this->insertRole('ou_admin', [CorePermissions::OUS_WRITE, CorePermissions::OUS_ASSIGN, CorePermissions::SETTINGS_WRITE]);

        $privParent = $this->insertOu('PrivilegedParent', null);
        $otherParent = $this->insertOu('PlainParent', null);
        $childOu = $this->insertOu('ChildUnit', $privParent);
        $this->assignRoleToOu($privParent, $adminRole);

        $assignerId = $this->insertUser('assigner@example.test', $ouAssignRole);
        $memberId = $this->insertUser('member@example.test', $ouAssignRole, $childOu);

        $ousHandler = new OusApiHandler($this->pdo, $this->hooks, $this->grantGuard);

        // #2681: Lower-privileged caller cannot remove higher-privileged role from an OU.
        $remRes = $ousHandler->removeRole(
            $this->authedRequest('DELETE', "/api/ous/{$privParent}/roles/{$adminRole}", $assignerId),
            ['ouId' => (string) $privParent, 'roleId' => (string) $adminRole]
        );
        self::assertSame(403, $remRes->getStatusCode());

        // Populate worker cache: member currently inherits settings:write from PrivilegedParent.
        self::assertTrue($this->baseRoleChecker->hasPermissionForProfile($memberId, CorePermissions::SETTINGS_WRITE, $this->tenantId));

        // #2681: Re-parenting ChildUnit under PlainParent clears RoleChecker cache immediately.
        $adminId = $this->insertUser('ouadmin@example.test', $adminRole);
        $updRes = $ousHandler->update(
            $this->authedRequest('PATCH', "/api/ous/{$childOu}", $adminId, ['parent_id' => $otherParent]),
            ['id' => (string) $childOu]
        );
        self::assertSame(200, $updRes->getStatusCode());
        self::assertFalse($this->baseRoleChecker->hasPermissionForProfile($memberId, CorePermissions::SETTINGS_WRITE, $this->tenantId));
    }

    /** @param array<string, mixed>|null $json */
    private function authedRequest(string $method, string $path, int $profileId, ?array $json = null): Request
    {
        $req = new Request(
            $method,
            $path,
            ['Content-Type' => 'application/json'],
            $json !== null ? (string) json_encode($json) : ''
        );
        $req->user = (object) ['profile_id' => $profileId, 'active_tenant_id' => $this->tenantId];

        return $req;
    }

    private function insertTenant(): int
    {
        $slug = 'rbac-harden-' . bin2hex(random_bytes(4));
        $this->pdo->prepare('INSERT INTO tenants (name, slug) VALUES (?, ?)')->execute(['RBAC Test', $slug]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<string> $permissions */
    private function insertRole(string $name, array $permissions): int
    {
        $uniqueName = $name . '_' . bin2hex(random_bytes(3));
        $this->pdo->prepare('INSERT INTO roles (tenant_id, name, description, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$this->tenantId, $uniqueName, $uniqueName]);
        $roleId = (int) $this->pdo->lastInsertId();

        foreach ($permissions as $perm) {
            $find = $this->pdo->prepare('SELECT id FROM permissions WHERE name = ?');
            $find->execute([$perm]);
            $permId = $find->fetchColumn();
            if ($permId === false) {
                $this->pdo->prepare('INSERT INTO permissions (name, created_at) VALUES (?, NOW())')->execute([$perm]);
                $permId = $this->pdo->lastInsertId();
            }
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())')
                ->execute([$roleId, (int) $permId]);
        }

        return $roleId;
    }

    private function insertOu(string $name, ?int $parentId): int
    {
        $slug = strtolower($name) . '-' . bin2hex(random_bytes(3));
        $this->pdo->prepare('INSERT INTO organizational_units (tenant_id, name, slug, parent_id, created_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$this->tenantId, $name, $slug, $parentId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function assignRoleToOu(int $ouId, int $roleId): void
    {
        $this->pdo->prepare('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id) VALUES (?, ?, ?)')
            ->execute([$this->tenantId, $ouId, $roleId]);
    }

    private function insertUser(string $email, int $roleId, ?int $ouId = null): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, ?, false, 0, 0, NOW(), NOW())"
        )->execute([$email, password_hash('InitPass!2026', PASSWORD_BCRYPT)]);
        $profileId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, is_primary, verified, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$profileId, strtolower($email)]);
        $this->insertMembership($profileId, $roleId, $ouId, true);

        return $profileId;
    }

    private function insertMembership(int $profileId, int $roleId, ?int $ouId, bool $primary): int
    {
        $primaryLit = $primary ? 'true' : 'false';
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at) VALUES (?, ?, ?, ?, {$primaryLit}, 'active', NOW())")
            ->execute([$profileId, $this->tenantId, $roleId, $ouId]);

        return (int) $this->pdo->lastInsertId();
    }
}
