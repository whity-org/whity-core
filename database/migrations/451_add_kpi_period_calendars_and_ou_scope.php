<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * KPIs by the workspace's own periods and for a unit with the units beneath it
 * (#2863, design section 48 §4.3).
 *
 * - `kpi_period_calendars`: a workspace's named calendars, such as Terms or
 *   Fiscal years. `plugin` is null for one made in the settings, or the slug
 *   of the plugin that keeps it in step with its own table; `calendar_key` is
 *   that plugin's key under its namespace (`acme_school.terms`), null for the
 *   settings' own.
 * - `kpi_periods`: the periods of a calendar, each with its first and last
 *   day, both included. Periods of one calendar never overlap (checked by the
 *   service, because neither engine can say so in a constraint both share).
 *   `period_key` is the plugin's own stable name for one.
 * - `kpis.period_calendar_id`: the calendar of a KPI counted with the new
 *   `period` cadence. Not a foreign key, so that SQLite can drop it again on
 *   the way down; the service refuses to remove a calendar a KPI uses.
 * - `kpis.for_ou`: the KPI is about `ou_id` and every unit beneath it, where
 *   `for_branch` is about `ou_id` alone. Like `for_branch`, it stays true
 *   when the unit is deleted, so the KPI never turns into the whole company's.
 * - The `cadence` check also allows `period`. PostgreSQL swaps the check;
 *   SQLite, which can't change one, makes the table again with every row.
 *
 * Existing KPIs are untouched: week, month and quarter, the whole company or
 * one branch, as before. No permission is added: calendars are read with
 * `goals:read` and changed with `goals:manage`.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class AddKpiPeriodCalendarsAndOuScope
{
    private const KPI_COLUMNS = [
        'period_calendar_id' => 'INTEGER',
        'for_ou' => 'BOOLEAN NOT NULL DEFAULT FALSE',
    ];

    private const OLD_CHECK = "CHECK (cadence IN ('week', 'month', 'quarter'))";
    private const NEW_CHECK = "CHECK (cadence IN ('week', 'month', 'quarter', 'period'))";

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS kpi_period_calendars (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                calendar_key            VARCHAR(130),
                plugin                  VARCHAR(64),
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kpi_period_calendars_key ON kpi_period_calendars(tenant_id, calendar_key) WHERE calendar_key IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpi_period_calendars_tenant ON kpi_period_calendars(tenant_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS kpi_periods (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                calendar_id             INTEGER       NOT NULL REFERENCES kpi_period_calendars(id) ON DELETE CASCADE,
                period_key              VARCHAR(100),
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                starts_on               DATE          NOT NULL,
                ends_on                 DATE          NOT NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (ends_on >= starts_on)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kpi_periods_key ON kpi_periods(tenant_id, calendar_id, period_key) WHERE period_key IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpi_periods_calendar ON kpi_periods(tenant_id, calendar_id, starts_on)');

        $pgsql = self::isPostgres($db);
        foreach (self::KPI_COLUMNS as $column => $type) {
            if ($pgsql) {
                $db->exec("ALTER TABLE kpis ADD COLUMN IF NOT EXISTS {$column} {$type}");
            } elseif (!self::sqliteHasColumn($db, 'kpis', $column)) {
                // migration-lint: allow not-idempotent (guarded by sqliteHasColumn: SQLite has no ADD COLUMN IF NOT EXISTS)
                $db->exec("ALTER TABLE kpis ADD COLUMN {$column} {$type}");
            }
        }
        if ($pgsql) {
            self::cadenceCheck($db, self::NEW_CHECK);
        } else {
            self::rebuildOnSqlite($db, self::OLD_CHECK, self::NEW_CHECK);
        }
    }

    public static function down(Database $db): void
    {
        // A KPI by a calendar means nothing without it: it goes with the feature.
        $db->exec("DELETE FROM kpis WHERE cadence = 'period'");
        $pgsql = self::isPostgres($db);
        if ($pgsql) {
            self::cadenceCheck($db, self::OLD_CHECK);
        } else {
            self::rebuildOnSqlite($db, self::NEW_CHECK, self::OLD_CHECK);
        }
        foreach (array_reverse(array_keys(self::KPI_COLUMNS)) as $column) {
            if ($pgsql) {
                $db->exec("ALTER TABLE kpis DROP COLUMN IF EXISTS {$column}");
            } elseif (self::sqliteHasColumn($db, 'kpis', $column)) {
                $db->exec("ALTER TABLE kpis DROP COLUMN {$column}");
            }
        }
        $db->exec('DROP TABLE IF EXISTS kpi_periods');
        $db->exec('DROP TABLE IF EXISTS kpi_period_calendars');
    }

    private static function cadenceCheck(Database $db, string $check): void
    {
        // Whatever the check was named when the table was made, it is the one on `cadence`.
        $stmt = $db->query(
            "SELECT conname FROM pg_constraint
              WHERE conrelid = 'kpis'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%cadence%'"
        );
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        foreach ($names as $name) {
            $db->exec('ALTER TABLE kpis DROP CONSTRAINT IF EXISTS "' . str_replace('"', '', (string) $name) . '"');
        }
        // migration-lint: allow constraint-not-valid (one row per KPI, at most 200 a workspace: the check is instant)
        $db->exec("ALTER TABLE kpis ADD CONSTRAINT kpis_cadence_check {$check}");
    }

    /**
     * SQLite can't change a CHECK, so the table is made again from its own
     * definition with the other check, and every row is copied. Foreign keys
     * are off and renaming is the old kind while it happens, so `kpi_targets`
     * and `kpi_values` keep pointing at `kpis` and lose nothing.
     */
    private static function rebuildOnSqlite(Database $db, string $from, string $to): void
    {
        $stmt = $db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'kpis'");
        $sql = (string) $stmt->fetchColumn();
        $stmt->closeCursor();
        if (str_contains($sql, $to)) {
            return;
        }
        if (substr_count($sql, $from) !== 1) {
            throw new \RuntimeException('kpis has a cadence check this migration does not know; nothing was changed');
        }
        $ddl = str_replace($from, $to, $sql);
        $pdo = $db->getPdo();
        $fk = $pdo->query('PRAGMA foreign_keys');
        $foreignKeys = $fk === false ? 1 : (int) $fk->fetchColumn();
        $fk?->closeCursor();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA legacy_alter_table = ON');
        try {
            $pdo->exec('DROP TABLE IF EXISTS kpis_old_451');
            $pdo->exec('ALTER TABLE kpis RENAME TO kpis_old_451');
            $pdo->exec($ddl);
            $pdo->exec('INSERT INTO kpis SELECT * FROM kpis_old_451');
            $pdo->exec('DROP TABLE kpis_old_451');
        } finally {
            $pdo->exec('PRAGMA legacy_alter_table = OFF');
            $pdo->exec('PRAGMA foreign_keys = ' . ($foreignKeys === 1 ? 'ON' : 'OFF'));
        }
        // migration-lint: allow index-not-concurrent (SQLite only, on the table just made again: nothing else writes to it meanwhile)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpis_tenant ON kpis(tenant_id, archived_at)');
        // migration-lint: allow index-not-concurrent (as above)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpis_counted ON kpis(source, archived_at, last_night_on)');
    }

    private static function isPostgres(Database $db): bool
    {
        return (string) $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    private static function sqliteHasColumn(Database $db, string $table, string $column): bool
    {
        $stmt = $db->query("PRAGMA table_info({$table})");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }
}
