<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;

/**
 * The platform the caller's own workspace owns (WHIT-1519, design section 45
 * §4.1). It is the proof every read across vendors asks for: it can only be made
 * from the workspace the request is in, so a platform id sent by a browser can
 * never become one.
 *
 * Anything that reads or changes VENDORS' rows for an owner takes this, not an
 * int. A platform's own rules, plans and categories hold no vendor's data, so
 * those are read by id.
 */
final class OwnedPlatform
{
    private function __construct(
        public readonly int $id,
        public readonly int $ownerTenantId,
    ) {
    }

    /**
     * The workspace's platform, or null when it has none. Tenant 0 never has one.
     *
     * @param int $tenantId the workspace the request is in, never a value it sent
     */
    public static function of(InventoryDb $db, int $tenantId): ?self
    {
        if ($tenantId <= 0) {
            return null;
        }
        $row = $db->one('SELECT id FROM platforms WHERE owner_tenant_id = :tenant_id', [':tenant_id' => $tenantId]);

        return $row === null ? null : new self((int) $row['id'], $tenantId);
    }

    /**
     * Wait for any other change to this platform, its plans, categories and
     * vendors, and hold others off until this transaction ends. What was read
     * before may be old by then, so read it again.
     *
     * @return string the platform's currency as it is now
     */
    public function alone(InventoryDb $db): string
    {
        $row = $db->one(
            'SELECT currency FROM platforms WHERE owner_tenant_id = :tenant_id' . ($db->isPostgres() ? ' FOR UPDATE' : ''),
            [':tenant_id' => $this->ownerTenantId]
        );

        return (string) ($row['currency'] ?? throw PlatformRejectedException::notFound('Platform'));
    }
}
