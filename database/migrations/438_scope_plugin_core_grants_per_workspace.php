<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;
use Whity\Database\Migration\Backfill;
use Whity\Database\Migration\SafeIndex;

/**
 * ScopePluginCoreGrantsPerWorkspace (WHIT-1592): an operator approves a core
 * permission for a plugin's role per workspace, also when the role is global.
 *
 * A plugin's roles are usually global (`roles.tenant_id` NULL): the loader
 * seeds them at boot. `plugin_core_grants` was unique on
 * (role_id, plugin_key, permission), so a global role could be approved only
 * once, for every workspace at the same time. The key now includes
 * `tenant_id`, so the same global role can be approved in workspace 1 and not
 * in workspace 2. `tenant_id` 0 still means an approval for every workspace,
 * and every approval that exists on a global role is one (it wrote the
 * `role_permissions` row that holds everywhere), so nothing that works today
 * changes.
 *
 * On PostgreSQL the new unique index is built concurrently and then becomes
 * the constraint; the old one is dropped after, so the running release keeps
 * a key it can use throughout. SQLite (tests) can't change a UNIQUE, so there
 * the table is made again.
 *
 * Idempotent and reversible. Going back keeps the oldest row of each
 * (role_id, plugin_key, permission), as the old key allows only one.
 */
final class ScopePluginCoreGrantsPerWorkspace
{
    private const OLD_KEY = 'plugin_core_grants_role_id_plugin_key_permission_key';
    private const NEW_KEY = 'plugin_core_grants_tenant_role_plugin_permission_key';

    public static function up(Database $db): void
    {
        // What exists keeps working: an approval on a global role wrote a
        // role_permissions row that holds in every workspace, so it is an
        // approval for every workspace (tenant_id 0). Before this migration
        // only 0 could name a global role; this makes sure of it.
        Backfill::inBatches(
            $db,
            table: 'plugin_core_grants',
            set: 'tenant_id = 0',
            where: 'tenant_id <> 0
                AND role_id IN (SELECT id FROM roles WHERE tenant_id IS NULL)
                AND NOT EXISTS (
                    SELECT 1 FROM plugin_core_grants g0
                     WHERE g0.tenant_id = 0 AND g0.role_id = plugin_core_grants.role_id
                       AND g0.plugin_key = plugin_core_grants.plugin_key AND g0.permission = plugin_core_grants.permission
                )',
        );
        if (self::isPgsql($db)) {
            self::addKey($db, self::NEW_KEY, 'tenant_id, role_id, plugin_key, permission');
            $db->exec('ALTER TABLE plugin_core_grants DROP CONSTRAINT IF EXISTS ' . self::OLD_KEY);

            return;
        }
        self::rebuildOnSqlite($db, 'tenant_id, role_id, plugin_key, permission');
    }

    public static function down(Database $db): void
    {
        Backfill::deleteInBatches(
            $db,
            table: 'plugin_core_grants',
            where: 'id NOT IN (SELECT MIN(id) FROM plugin_core_grants GROUP BY role_id, plugin_key, permission)',
        );
        if (self::isPgsql($db)) {
            self::addKey($db, self::OLD_KEY, 'role_id, plugin_key, permission');
            $db->exec('ALTER TABLE plugin_core_grants DROP CONSTRAINT IF EXISTS ' . self::NEW_KEY);

            return;
        }
        self::rebuildOnSqlite($db, 'role_id, plugin_key, permission');
    }

    private static function isPgsql(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    /** A unique index built without blocking writes, then made the constraint (PostgreSQL). */
    private static function addKey(Database $db, string $name, string $columns): void
    {
        $exists = $db->getPdo()->prepare(
            "SELECT 1 FROM pg_constraint WHERE conname = :name AND conrelid = 'plugin_core_grants'::regclass"
        );
        $exists->execute([':name' => $name]);
        if ($exists->fetchColumn() !== false) {
            return;
        }
        SafeIndex::create($db, $name, 'plugin_core_grants', $columns, unique: true);
        $db->exec("ALTER TABLE plugin_core_grants ADD CONSTRAINT {$name} UNIQUE USING INDEX {$name}");
    }

    /** SQLite only (the test databases): it can't change a UNIQUE, so the table is made again. */
    private static function rebuildOnSqlite(Database $db, string $unique): void
    {
        $db->exec('DROP TABLE IF EXISTS plugin_core_grants_next');
        $db->exec(
            "CREATE TABLE IF NOT EXISTS plugin_core_grants_next (
                id                     INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id              INTEGER NOT NULL,
                plugin_key             TEXT    NOT NULL,
                role_id                INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                permission             TEXT    NOT NULL,
                approved_by_profile_id INTEGER NULL REFERENCES profiles(id) ON DELETE SET NULL,
                created_at             TEXT    NOT NULL DEFAULT (datetime('now')),
                UNIQUE ({$unique})
            )"
        );
        $db->exec(
            'INSERT INTO plugin_core_grants_next (id, tenant_id, plugin_key, role_id, permission, approved_by_profile_id, created_at)
             SELECT id, tenant_id, plugin_key, role_id, permission, approved_by_profile_id, created_at FROM plugin_core_grants'
        );
        $db->exec('DROP TABLE IF EXISTS plugin_core_grants');
        $db->exec('ALTER TABLE plugin_core_grants_next RENAME TO plugin_core_grants');
        // migration-lint: allow index-not-concurrent (SQLite only: the table was just made again in this statement list)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_plugin_core_grants_tenant_plugin ON plugin_core_grants (tenant_id, plugin_key)');
    }
}
