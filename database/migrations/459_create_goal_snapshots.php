<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateGoalSnapshots — one row a day for each open goal (WHIT-1512, design
 * section 48 §7): its progress (hundredths of a percent, null when it has
 * none yet) and its verdict that day. Snapshots begin on the day a goal is
 * made; Whity never invents a past.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateGoalSnapshots
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS goal_snapshots (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                goal_id                 INTEGER       NOT NULL REFERENCES goals(id) ON DELETE CASCADE,
                on_date                 DATE          NOT NULL,
                progress                INTEGER,
                verdict                 VARCHAR(15)   NOT NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_goal_snapshots_day ON goal_snapshots(tenant_id, goal_id, on_date)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS goal_snapshots');
    }
}
