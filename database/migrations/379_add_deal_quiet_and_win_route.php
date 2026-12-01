<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddDealQuietAndWinRoute — the going-quiet notice and wins that wait for a
 * manager (WHIT-1459, design section 42 §10.1, §10.3, register CR.24-CR.29).
 *
 * - `crm_deals.quiet_told_at`: when the owner was told the deal went quiet.
 *   The daily job tells them once; any activity or stage change after it
 *   starts the count again.
 * - `crm_deals.win_route_id` and `win_value_minor`: a win waiting on the
 *   `crm.deal_won` route (off unless the workspace chose a route). The deal
 *   stays open until the route is approved; turned down, both are cleared.
 *
 * Idempotent and reversible.
 */
final class AddDealQuietAndWinRoute
{
    public static function up(Database $db): void
    {
        // migration-lint: allow add-column-not-null-default (a nullable column, no default, no rewrite)
        $db->exec('ALTER TABLE crm_deals ADD COLUMN IF NOT EXISTS quiet_told_at TIMESTAMP');
        // @reference-lint-ignore: the route of a pending win; kept as a number so a removed route leaves the deal readable
        $db->exec('ALTER TABLE crm_deals ADD COLUMN IF NOT EXISTS win_route_id INTEGER');
        $db->exec('ALTER TABLE crm_deals ADD COLUMN IF NOT EXISTS win_value_minor BIGINT');
        // migration-lint: allow index-not-concurrent (crm_deals is days old)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_open_quiet ON crm_deals(status, quiet_told_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_crm_deals_open_quiet');
        $db->exec('ALTER TABLE crm_deals DROP COLUMN IF EXISTS win_value_minor');
        $db->exec('ALTER TABLE crm_deals DROP COLUMN IF EXISTS win_route_id');
        $db->exec('ALTER TABLE crm_deals DROP COLUMN IF EXISTS quiet_told_at');
    }
}
