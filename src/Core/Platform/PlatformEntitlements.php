<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;

/**
 * What a vendor's plan on its platform limits (WHIT-1519, design section 45
 * §4.3). It sits beside the workspace's own entitlements and neither raises the
 * other: a block asks both, and the lower one counts.
 */
final class PlatformEntitlements
{
    /** How many listings a vendor can have on sale (MK3). */
    public const LISTINGS = 'listings.max';
    /** How many platform orders a vendor can take in a month (MK4). */
    public const ORDERS = 'orders.per_month';

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * The vendor's limit, or null for none: no plan, nothing about it in the
     * plan, or a workspace on no platform.
     */
    public function limit(int $vendorTenantId, string $key): ?int
    {
        $row = $this->db->one(
            "SELECT pl.limits FROM platform_vendors v JOIN platform_plans pl ON pl.platform_id = v.platform_id AND pl.id = v.plan_id
              WHERE v.tenant_id = :tenant_id AND v.status IN ('approved', 'suspended')",
            [':tenant_id' => $vendorTenantId]
        );
        $limit = $row === null ? null : (PlatformInput::json($row['limits'])[$key] ?? null);

        return is_int($limit) ? $limit : null;
    }

    /** Whether a vendor that has this many may have one more. */
    public function allowsOneMore(int $vendorTenantId, string $key, int $has): bool
    {
        $limit = $this->limit($vendorTenantId, $key);

        return $limit === null || $has < $limit;
    }
}
