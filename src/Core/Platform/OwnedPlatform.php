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
        public readonly string $currency,
    ) {
    }

    /** The workspace's platform, or null when it has none. Tenant 0 never has one. */
    public static function of(InventoryDb $db, int $tenantId): ?self
    {
        if ($tenantId <= 0) {
            return null;
        }
        $row = $db->one('SELECT id, currency FROM platforms WHERE owner_tenant_id = :tenant_id', [':tenant_id' => $tenantId]);

        return $row === null ? null : new self((int) $row['id'], $tenantId, (string) $row['currency']);
    }
}
