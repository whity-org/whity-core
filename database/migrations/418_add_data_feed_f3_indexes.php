<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddDataFeedF3Indexes — `(tenant_id, <change column>, id)` indexes on the
 * tables the data feed's F3 datasets page by change, for incremental refresh
 * (WHIT-1554, design section 43 §5.3, §10 F3, DF.7).
 *
 * Deals, leads, activities, bookings and quotes change through `updated_at`;
 * a deal move never changes, so it pages by `moved_at`; a journal line by its
 * entry's `posted_at`. Bills share `acc_invoices`, indexed in F1 (383).
 * Pipelines, stages, items and staff are a few hundred rows per workspace and
 * need none.
 *
 * Idempotent and reversible. No new tables.
 */
final class AddDataFeedF3Indexes
{
    private const INDEXES = [
        'idx_crm_deals_feed' => 'crm_deals(tenant_id, updated_at, id)',
        'idx_crm_leads_feed' => 'crm_leads(tenant_id, updated_at, id)',
        'idx_crm_activities_feed' => 'crm_activities(tenant_id, updated_at, id)',
        'idx_crm_deal_moves_feed' => 'crm_deal_moves(tenant_id, moved_at, id)',
        'idx_calendar_bookings_feed' => 'calendar_bookings(tenant_id, updated_at, id)',
        'idx_sales_quotes_feed' => 'sales_quotes(tenant_id, updated_at, id)',
        'idx_acc_entries_feed' => 'acc_entries(tenant_id, posted_at, id)',
    ];

    public static function up(Database $db): void
    {
        foreach (self::INDEXES as $name => $on) {
            // migration-lint: allow index-not-concurrent (a few thousand rows per workspace at most; no real customers yet, owner 16 Nov 2026)
            $db->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$on}");
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_reverse(array_keys(self::INDEXES)) as $name) {
            $db->exec("DROP INDEX IF EXISTS {$name}");
        }
    }
}
