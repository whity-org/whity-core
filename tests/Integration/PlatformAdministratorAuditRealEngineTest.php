<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\RolesApiHandler;
use Whity\Api\TenantsApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditPresenter;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * What somebody does to a workspace from the System workspace stands in that
 * workspace's own activity log, and says who it was (WHIT-2127).
 */
final class PlatformAdministratorAuditRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const FLOWERS = 2;
    private const CAFE = 3;
    private const OPERATOR = 90;
    private const OMAR = 91;

    private PDO $pdo;
    private HookManager $hooks;
    private AuditLogger $audit;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (1, 'Example Bakery'), (2, 'Example Flowers'), (3, 'Example Cafe')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (50, 'helper', '', NULL, NOW()), (51, 'baker', '', 1, NOW())");
        $this->person(self::OPERATOR, 'Sara Example', [[0, 'admin', 'member']]);
        $this->person(self::OMAR, 'Omar Example', [[self::BAKERY, 'helper', 'member'], [self::FLOWERS, 'user', 'member'], [self::CAFE, 'user', 'customer']]);

        $this->hooks = new HookManager();
        $this->audit = new AuditLogger($this->pdo);
        $this->audit->subscribe($this->hooks);
        $this->actFrom(0, self::OPERATOR);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        AuditContext::reset();
    }

    public function testTheirRowInAWorkspaceSaysPlatformAdministrator(): void
    {
        $this->audit->record('user.updated', ['tenant_id' => self::BAKERY, 'target_type' => 'user', 'target_id' => self::OMAR]);
        $this->audit->record('user.updated', ['tenant_id' => 0, 'target_type' => 'user', 'target_id' => self::OPERATOR]);

        $rows = $this->rows();
        self::assertSame(['Sara Example (platform administrator) changed Omar Example', 'Sara Example changed Sara Example'], $this->sentences($rows));
        self::assertTrue($rows[0]['metadata']['_platform_admin'] ?? false);
        self::assertArrayNotHasKey('_platform_admin', $rows[1]['metadata'], 'in their own workspace they are a colleague');
    }

    /** An app hears who it was too; the values stay out. */
    public function testAConnectedAiAppReadsTheMark(): void
    {
        $this->audit->record('user.updated', ['tenant_id' => self::BAKERY, 'target_type' => 'user', 'target_id' => self::OMAR, 'metadata' => ['before' => 'x']]);
        $stmt = $this->pdo->query('SELECT * FROM audit_log');
        self::assertNotFalse($stmt);
        $raw = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));

        $shown = McpCallerScope::runAs((object) ['profile_id' => self::OMAR], fn (): array => (new AuditPresenter($this->pdo))->shown($raw));

        self::assertSame('{"_platform_admin":true}', $shown[0]['metadata'] ?? null);
    }

    /** Neither a colleague, nor an event that says so itself, gets the mark. */
    public function testNobodyElseIsMarkedAndTheCallerCannotDecideIt(): void
    {
        $this->actFrom(self::BAKERY, self::OMAR);
        $this->hooks->dispatch('user.updated', ['id' => self::OMAR, 'tenant_id' => self::BAKERY, '_platform_admin' => true]);
        $this->actFrom(0, self::OPERATOR);
        // Leaving it out does not work either.
        $this->hooks->dispatch('user.updated', ['id' => self::OMAR, 'tenant_id' => self::BAKERY, '_platform_admin' => false]);
        // Somebody other than the one asking, such as a failed sign-in.
        $this->audit->record('auth.login.failure', ['tenant_id' => self::BAKERY, 'actor_user_id' => self::OMAR]);
        $this->audit->record('auth.login.failure', ['tenant_id' => self::BAKERY, 'actor_user_id' => null]);

        self::assertSame([false, true, false, false], array_map(
            static fn (array $row): bool => ($row['metadata']['_platform_admin'] ?? false) === true,
            $this->rows(),
        ));
    }

    public function testAWorkspacesOwnRoleIsInItsOwnLog(): void
    {
        $roles = new RolesApiHandler($this->pdo, $this->hooks);
        self::assertSame(200, $roles->update($this->request('PATCH', ['description' => 'Bakes']), ['id' => '51'])->getStatusCode());
        self::assertSame(200, $roles->delete($this->request('DELETE'), ['id' => '51'])->getStatusCode());

        $rows = $this->rows();
        self::assertSame([[self::BAKERY, 'role.updated'], [self::BAKERY, 'role.deleted']], $this->where($rows));
        self::assertSame([
            'Sara Example (platform administrator) changed role baker',
            'Sara Example (platform administrator) deleted role baker',
        ], $this->sentences($rows), 'a deleted role keeps its name in the log');
    }

    public function testARoleSharedByAllIsInTheLogOfEachWorkspaceThatUsesIt(): void
    {
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, created_at) VALUES (7, 2, 'Shop', 'shop', NOW())");
        $this->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id, created_at) VALUES (2, 7, 50, NOW())');

        $done = (new RolesApiHandler($this->pdo, $this->hooks))->update($this->request('PATCH', ['description' => 'Helps']), ['id' => '50']);

        self::assertSame(200, $done->getStatusCode(), $done->getBody());
        $rows = $this->rows();
        self::assertSame([[0, 'role.updated'], [self::BAKERY, 'role.updated'], [self::FLOWERS, 'role.updated']], $this->where($rows));
        foreach ($rows as $row) {
            self::assertArrayNotHasKey(AuditLogger::USED_IN, $row['metadata'], 'no workspace reads which others use it');
        }
        self::assertSame('Sara Example (platform administrator) changed role helper', $this->sentences($rows)[1]);
    }

    /** From inside a workspace nothing changes, and it learns nothing about others. */
    public function testAWorkspaceThatChangesItsOwnRoleGetsOnePlainRow(): void
    {
        $this->actFrom(self::BAKERY, self::OMAR);
        (new RolesApiHandler($this->pdo, $this->hooks))->update($this->request('PATCH', ['description' => 'Bakes']), ['id' => '51']);

        $rows = $this->rows();
        self::assertSame([[self::BAKERY, 'role.updated']], $this->where($rows));
        self::assertSame(['Omar Example changed role baker'], $this->sentences($rows));
    }

    public function testWhatIsDoneToAnAccountIsInEveryWorkspaceTheyAreStaffIn(): void
    {
        $this->audit->recordAboutPerson('auth.password_reset.admin_requested', self::OMAR, ['tenant_id' => 0]);
        self::assertSame([
            [self::BAKERY, 'auth.password_reset.admin_requested'],
            [self::FLOWERS, 'auth.password_reset.admin_requested'],
        ], $this->where($this->rows()), 'not where they are only a customer');

        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = 91');
        $this->audit->recordAboutPerson('auth.password_reset.approved', self::OMAR);
        $rows = $this->rows();
        self::assertSame([0, 'auth.password_reset.approved'], $this->where($rows)[2] ?? null, 'somebody in no workspace: ours, never lost');

        $this->actFrom(self::FLOWERS, self::OMAR);
        $this->audit->recordAboutPerson('auth.password_reset.approved', self::OPERATOR);
        self::assertSame([self::FLOWERS, 'auth.password_reset.approved'], $this->where($this->rows())[3] ?? null, 'from a workspace: its own log alone');
    }

    public function testANewPasswordFromUsIsInEveryWorkspaceTheyAreStaffIn(): void
    {
        // Their newest place, where they only buy.
        $this->pdo->exec("UPDATE memberships SET created_at = '2030-01-01 00:00:00' WHERE profile_id = 91 AND tenant_id = 3");
        $users = new UsersApiHandler($this->pdo, $this->hooks);
        $users->useAudit($this->audit);
        $done = $users->update($this->request('PATCH', ['password' => 'A-long-test-passphrase-9']), ['id' => (string) self::OMAR]);

        self::assertSame(200, $done->getStatusCode(), $done->getBody());
        $rows = $this->rows();
        $where = $this->where($rows);
        sort($where);
        self::assertSame([[self::BAKERY, 'user.updated'], [self::FLOWERS, 'user.updated']], $where);
        foreach ($rows as $row) {
            self::assertTrue($row['metadata']['sign_in_changed'] ?? false);
            self::assertTrue($row['metadata']['_platform_admin'] ?? false);
        }
        self::assertStringNotContainsString('A-long-test', (string) json_encode($rows));
    }

    public function testARenamedWorkspaceIsInItsOwnLog(): void
    {
        $done = (new TenantsApiHandler($this->pdo, $this->hooks))->update($this->request('PATCH', ['name' => 'Example Bakehouse']), ['id' => 1]);

        self::assertSame(200, $done->getStatusCode(), $done->getBody());
        $rows = $this->rows();
        self::assertSame([[self::BAKERY, 'tenant.updated']], $this->where($rows));
        self::assertSame(['Sara Example (platform administrator) changed workspace Example Bakehouse'], $this->sentences($rows));
    }

    private function actFrom(int $tenantId, int $profileId): void
    {
        MockRequestFactory::setTestTenant($tenantId);
        AuditContext::set($profileId, '203.0.113.7');
    }

    /** @param array<string, mixed>|null $body */
    private function request(string $method, ?array $body = null): Request
    {
        $request = new Request($method, '/api/x', [], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => AuditContext::getActorUserId(), 'active_tenant_id' => TenantContext::getTenantId()];

        return $request;
    }

    /** @param list<array{int, string, string}> $places */
    private function person(int $id, string $name, array $places): void
    {
        $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (?, ?, 'x', false, 0, 0, NOW(), NOW())")->execute([$id, $name]);
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')->execute([$id, "person{$id}@example.com"]);
        foreach ($places as [$tenantId, $role, $kind]) {
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at)
                VALUES (?, ?, (SELECT id FROM roles WHERE name = ? AND tenant_id IS NULL), 'active', ?, true, NOW())")->execute([$id, $tenantId, $role, $kind]);
        }
    }

    /** @return list<array<string, mixed>&array{metadata: array<string, mixed>}> */
    private function rows(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM audit_log ORDER BY id');
        self::assertNotFalse($stmt);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['metadata'] = (array) json_decode((string) $row['metadata'], true);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{int, string}>
     */
    private function where(array $rows): array
    {
        return array_map(static fn (array $row): array => [(int) $row['tenant_id'], (string) $row['action']], $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function sentences(array $rows): array
    {
        $raw = array_map(static fn (array $row): array => ['metadata' => (string) json_encode($row['metadata'])] + $row, $rows);

        return array_column((new AuditPresenter($this->pdo))->present($raw), 'sentence');
    }
}
