<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateMcpConnectedApps — the AI apps people connected over MCP (WHIT-1670).
 *
 * One row per person, workspace and app, written the first time the app uses
 * a token there and touched as it keeps calling: what it calls itself, how it
 * signs in (`oauth`, `user` for a personal key, `ai-agent`), the address it
 * last used, when it was first and last seen, and when access was removed. The
 * app is named by `app_key`, a hash of its client id (or of its key), never by
 * a token. Removing access refuses tokens issued before the removal; signing
 * in again afterwards gives the app access back.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTables.
 * Idempotent and reversible.
 */
final class CreateMcpConnectedApps
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS mcp_connected_apps (
                id              SERIAL PRIMARY KEY,
                tenant_id       INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id      INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                app_key         VARCHAR(80)   NOT NULL,
                name            VARCHAR(120)  NOT NULL,
                kind            VARCHAR(12)   NOT NULL,
                address         VARCHAR(100),
                first_used_at   TIMESTAMP     NOT NULL DEFAULT NOW(),
                last_used_at    TIMESTAMP     NOT NULL DEFAULT NOW(),
                revoked_at      TIMESTAMP,
                CHECK (kind IN (\'oauth\', \'user\', \'ai-agent\')),
                UNIQUE (tenant_id, profile_id, app_key)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_mcp_connected_apps_tenant ON mcp_connected_apps(tenant_id, last_used_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS mcp_connected_apps');
    }
}
