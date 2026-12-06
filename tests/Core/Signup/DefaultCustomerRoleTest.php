<?php

declare(strict_types=1);

namespace Tests\Core\Signup;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\DefaultCustomerRole;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Tenant\TenantProvisioner;

/**
 * WHIT-1534: every workspace starts with its own Customer role, chosen as the
 * role customers get, so inviting a customer works out of the box. It only
 * fills a gap: a saved choice is never changed, and sign-up stays off.
 */
final class DefaultCustomerRoleTest extends TestCase
{
    private PDO $pdo;
    private TenantSettingsRepository $store;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->store = new TenantSettingsRepository($this->pdo);
    }

    public function testANewWorkspaceGetsACustomerRoleWithNoPermissionsChosenForSignUp(): void
    {
        $tenantId = TenantProvisioner::withCoreSteps($this->pdo)->create('Example Bakery', 'example-bakery');

        $signup = (new WorkspaceSignupSettings($this->pdo))->get($tenantId);
        self::assertNotNull($signup['role_id']);
        self::assertSame('off', $signup['mode'], 'choosing the role does not open sign-up');
        self::assertSame(DefaultCustomerRole::NAME, $this->scalar("SELECT name FROM roles WHERE id = {$signup['role_id']}"));
        self::assertSame($tenantId, (int) $this->scalar("SELECT tenant_id FROM roles WHERE id = {$signup['role_id']}"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM role_permissions WHERE role_id = {$signup['role_id']}"));
    }

    public function testRunningAgainChangesNothingAndASavedChoiceStays(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (5, 'Nour Clinic', 'nour-clinic')");
        $step = new DefaultCustomerRole($this->pdo);

        $first = $step->ensure(5);
        self::assertNotNull($first);
        self::assertNull($step->ensure(5), 'already chosen');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM roles WHERE tenant_id = 5 AND name = 'Customer'"));

        // An admin chose "none": that is a choice, and it stays.
        $this->store->set(5, 'signup.role_id', '0');
        $step->provisionTenant(5, 'Nour Clinic');
        self::assertSame('0', $this->store->allForTenant(5)['signup.role_id']);
    }

    public function testACustomerRoleSomeoneGaveStaffPermissionsIsNotUsed(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (5, 'Nour Clinic', 'nour-clinic')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (950, 'Customer', '', 5, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 950, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'roles:write'");

        self::assertNull((new DefaultCustomerRole($this->pdo))->ensure(5));
        self::assertArrayNotHasKey('signup.role_id', $this->store->allForTenant(5));
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
