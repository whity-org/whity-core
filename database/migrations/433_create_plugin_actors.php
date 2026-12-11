<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreatePluginActors: who a plugin's background work acts as (WHIT-1592).
 *
 * - `plugin_actors`: one row per workspace, plugin and plugin role. The profile
 *   is a service account (`auth_method` 'service', one membership of status
 *   'service' in this workspace) named after the plugin, holding that role. A
 *   plugin's job passes it as `actingProfileId`, so what the job may do is what
 *   the operator granted the plugin's role here, and what it writes carries the
 *   plugin's name. The host makes the row the first time the plugin acts; it is
 *   kept after the plugin is turned off, so history keeps the name.
 *
 * Tenant-owned and named literally for TenantOwnedTablesTest and
 * CoreTablesTest. Idempotent and reversible.
 */
final class CreatePluginActors
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS plugin_actors (
                id           SERIAL PRIMARY KEY,
                tenant_id    INTEGER       NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                plugin_key   VARCHAR(255)  NOT NULL,
                role_id      INTEGER       NOT NULL REFERENCES roles(id)    ON DELETE CASCADE,
                profile_id   INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                created_at   TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_plugin_actors ON plugin_actors(tenant_id, plugin_key, role_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_plugin_actors_profile ON plugin_actors(tenant_id, profile_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS plugin_actors');
    }
}
