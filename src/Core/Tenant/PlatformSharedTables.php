<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use Whity\Sdk\Tenant\TenantTableRegistry;

/**
 * The tables a platform's owner reads across its vendors, and the ONLY ones on
 * which `platform_id = :platform_id` counts as a scope (WHIT-1519, design
 * section 45 §4.1, register MK.3).
 *
 * The tenant-predicate guard refuses that predicate on every other table, and
 * refuses any other tenant-owned table in a statement scoped by it. So adding a
 * table here is what lets another workspace read it: add one only when the spec
 * says a platform's owner sees it (MK.4: a vendor's status, plan, platform
 * orders, platform ledger, posts and reviews; never its books, contacts, staff
 * or chats). Each vendor-row table also needs its case in
 * CrossTenantRejectionRealEngineTest.
 *
 * A table may also carry `platform_id` before any owner may read it. It goes in
 * {@see notReadable()} instead, and the guard treats it as any other table of a
 * workspace. Every table with a `platform_id` is in exactly one of the two lists.
 *
 * In code the platform id comes from {@see \Whity\Core\Platform\OwnedPlatform},
 * never from a request.
 */
final class PlatformSharedTables
{
    /**
     * @var array<string, string> table => kind
     */
    private const TABLES = [
        // One row per platform, found by the workspace that owns it.
        'platforms' => TenantTableRegistry::PLATFORM_ROOT,
        // The platform's own: no vendor wrote them.
        'platform_rules' => TenantTableRegistry::PLATFORM_ROWS,
        'platform_plans' => TenantTableRegistry::PLATFORM_ROWS,
        'platform_categories' => TenantTableRegistry::PLATFORM_ROWS,
        // Its customers (WHIT-1593, §5.3): the owner sees them for support.
        'platform_customers' => TenantTableRegistry::PLATFORM_ROWS,
        // A vendor's status, plan and categories, and what it sent to join.
        'platform_vendors' => TenantTableRegistry::VENDOR_ROWS,
        'platform_applications' => TenantTableRegistry::VENDOR_ROWS,
        // Whether it has paid for its plan on the platform, and until when.
        'platform_subscriptions' => TenantTableRegistry::VENDOR_ROWS,
    ];

    /**
     * Tables that carry `platform_id` and that NO platform's owner may read. This
     * is where a new one goes: moving it to TABLES is the decision to open it.
     *
     * @var array<string, string> table => what its `platform_id` is for
     */
    private const NOT_READABLE = [
        // A workspace's customers' payments (WHIT-1518): money stays the vendor's.
        'pay_intents' => 'the platform a payment was taken on',
        'state_changes' => 'the platform a record was on when it changed state',
        'cat_listings' => 'the platform a listing is sold on',
        'promo_rules' => 'the platform a coupon or offer is for',
        'loy_programs' => 'the platform a loyalty programme is run for',
    ];

    /** @return array<string, string> table => what its `platform_id` is for */
    public static function notReadable(): array
    {
        return self::NOT_READABLE;
    }

    /** @return array<string, string> table => kind */
    public static function all(): array
    {
        return self::TABLES;
    }

    /** @return list<string> the tables whose rows belong to a vendor */
    public static function vendorRows(): array
    {
        return array_keys(self::TABLES, TenantTableRegistry::VENDOR_ROWS, true);
    }
}
