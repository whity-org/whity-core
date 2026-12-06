<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantProvisioningStep;

/**
 * A workspace's customers get a role out of the box (WHIT-1534).
 *
 * Inviting a contact to their account, and customer sign-up, both hand the
 * person the workspace's sign-up role (WHIT-915, WHIT-1428). A new workspace
 * had none, so the first invitation was refused until an admin found
 * Settings › Sign-up. Every workspace now starts with its own "Customer" role,
 * with no permissions at all, chosen as the sign-up role. A plugin's customer
 * screen adds its own permission to it when the admin turns the screen on
 * (WHIT-1438).
 *
 * It only ever FILLS A GAP: when the workspace never saved a sign-up role. A
 * role an admin chose, or "none" that an admin saved, is left alone, so running
 * this again (on every seed, {@see TenantProvisioningStep}, or before an
 * invitation) never undoes a choice. Choosing the role does not turn sign-up
 * on: the mode stays as it was (Off for a new workspace).
 *
 * The role must pass {@see CustomerSafeRole} like any other; an existing
 * "Customer" role that someone gave staff permissions is not used.
 */
final class DefaultCustomerRole implements TenantProvisioningStep
{
    public const NAME = 'Customer';

    public const DESCRIPTION = 'For your customers: they see their own bookings, bills and messages in your customer area, and nothing of the workspace’s own.';

    private readonly TenantSettingsRepository $settings;

    public function __construct(
        private readonly PDO $db,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->settings = new TenantSettingsRepository($db);
    }

    public function provisionTenant(int $tenantId, string $tenantName): void
    {
        try {
            $this->ensure($tenantId);
        } catch (\Throwable $e) {
            // A step never fails tenant creation; the invite path tries again.
            $this->logger?->warning('[DefaultCustomerRole] not set up: ' . $e::class);
        }
    }

    /**
     * Give the workspace its Customer role and choose it for sign-up, when no
     * sign-up role was ever saved. Returns the role now chosen, if this chose one.
     */
    public function ensure(int $tenantId): ?int
    {
        if ($tenantId <= 0 || array_key_exists(SettingsRegistry::SIGNUP_ROLE_ID, $this->settings->allForTenant($tenantId))) {
            return null;
        }
        $roleId = $this->existing($tenantId) ?? $this->create($tenantId);
        if ($roleId === null || !CustomerSafeRole::make($this->db)->isCustomerSafe($roleId, $tenantId)) {
            return null;
        }
        $this->settings->set($tenantId, SettingsRegistry::SIGNUP_ROLE_ID, (string) $roleId);

        return $roleId;
    }

    private function existing(int $tenantId): ?int
    {
        $stmt = $this->db->prepare('SELECT id FROM roles WHERE tenant_id = ? AND name = ?');
        $stmt->execute([$tenantId, self::NAME]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function create(int $tenantId): ?int
    {
        // Postgres: a failed insert inside the caller's transaction would
        // poison it, so it runs under a savepoint there.
        $savepoint = $this->db->inTransaction() && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        if ($savepoint) {
            $this->db->exec('SAVEPOINT default_customer_role');
        }
        try {
            $this->db->prepare('INSERT INTO roles (name, description, tenant_id, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')
                ->execute([self::NAME, self::DESCRIPTION, $tenantId]);
            if ($savepoint) {
                $this->db->exec('RELEASE SAVEPOINT default_customer_role');
            }
        } catch (\PDOException) {
            // Another request made it first: the row is there.
            if ($savepoint) {
                $this->db->exec('ROLLBACK TO SAVEPOINT default_customer_role');
            }
        }

        return $this->existing($tenantId);
    }
}
