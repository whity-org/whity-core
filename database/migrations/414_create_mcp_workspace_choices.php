<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The workspace a person last chose for an app connected to all of their
 * workspaces (WHIT-1532): one row per workspace, person and app, the newest
 * `chosen_us` being the current choice. Owned by the workspace, so it goes with
 * it; read only through the person's memberships, and re-checked against an
 * active one on every call.
 *
 * Idempotent and reversible.
 */
final class CreateMcpWorkspaceChoices
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS mcp_workspace_choices (
                id         SERIAL PRIMARY KEY,
                tenant_id  INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id INTEGER     NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                client_key VARCHAR(64) NOT NULL,
                chosen_us  BIGINT      NOT NULL,
                created_at TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_mcp_workspace_choices ON mcp_workspace_choices (tenant_id, profile_id, client_key)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_mcp_workspace_choices_person ON mcp_workspace_choices (profile_id, client_key)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS mcp_workspace_choices');
    }
}
