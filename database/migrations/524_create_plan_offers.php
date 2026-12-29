<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Plans offered to chosen workspaces only (WHIT-2186).
 *
 * `plans.is_private` is off for every plan that exists, so nothing changes until
 * the operator marks one. `plan_offers` holds the workspaces a private plan is
 * offered to; a workspace already on the plan needs no row. Who sees what is
 * decided in {@see \Whity\Core\Plan\PlanVisibility}, nowhere else.
 */
final class CreatePlanOffers
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE plans ADD COLUMN IF NOT EXISTS is_private BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('
            CREATE TABLE IF NOT EXISTS plan_offers (
                tenant_id  INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                plan_id    BIGINT    NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
                offered_at TIMESTAMP NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, plan_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_plan_offers_plan ON plan_offers (plan_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_plan_offers_plan');
        $db->exec('DROP TABLE IF EXISTS plan_offers');
        $db->exec('ALTER TABLE plans DROP COLUMN IF EXISTS is_private');
    }
}
