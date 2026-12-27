<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * AI apps connected in a person's name ask before they change anything (WHIT-1892).
 *
 * `asks_first` says whether what an app asks to change waits for the person: on
 * `mcp_tokens` for an app with a personal key, on `mcp_connected_apps` for one
 * that signs in. The connections that exist now read false and keep working as
 * they do. The column's own default is true, so a way of connecting that
 * forgets to say gives an app that asks.
 *
 * `agent_proposals.principal_kind` is what the approved call runs as: null is an
 * agent, as before; otherwise the kind of the person's own app that asked.
 *
 * `mcp_connected_apps.scope` is what the app's newest sign-in allows, issued at
 * `scope_issued_at` (Unix time): an approved call runs with no more than that.
 *
 * Idempotent and reversible.
 */
final class AddAskBeforeChanges
{
    private const TABLES = ['mcp_tokens', 'mcp_connected_apps'];

    public static function up(Database $db): void
    {
        $pgsql = $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        foreach (self::TABLES as $table) {
            if ($pgsql) {
                $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS asks_first BOOLEAN NOT NULL DEFAULT FALSE");
                $db->exec("ALTER TABLE {$table} ALTER COLUMN asks_first SET DEFAULT TRUE");
            } elseif (!self::sqliteHasColumn($db, $table)) {
                // SQLite can't change a default, so the rows that exist are written instead.
                // migration-lint: allow not-idempotent (guarded by sqliteHasColumn)
                $db->exec("ALTER TABLE {$table} ADD COLUMN asks_first BOOLEAN NOT NULL DEFAULT TRUE");
                $db->exec("UPDATE {$table} SET asks_first = FALSE");
            }
        }
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS principal_kind VARCHAR(12)');
        $db->exec('ALTER TABLE mcp_connected_apps ADD COLUMN IF NOT EXISTS scope TEXT');
        $db->exec('ALTER TABLE mcp_connected_apps ADD COLUMN IF NOT EXISTS scope_issued_at BIGINT');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE mcp_connected_apps DROP COLUMN IF EXISTS scope_issued_at');
        $db->exec('ALTER TABLE mcp_connected_apps DROP COLUMN IF EXISTS scope');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS principal_kind');
        foreach (self::TABLES as $table) {
            $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS asks_first");
        }
    }

    private static function sqliteHasColumn(Database $db, string $table): bool
    {
        $stmt = $db->getPdo()->query("PRAGMA table_info({$table})");
        $columns = $stmt === false ? [] : array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'name');
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        return in_array('asks_first', $columns, true);
    }
}
